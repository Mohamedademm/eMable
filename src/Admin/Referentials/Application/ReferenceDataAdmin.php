<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Property\Domain\ReferenceId;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Uid\Uuid;

/**
 * Administration des referentiels (L4, tache 4.0) : gouvernorats, villes, quartiers, types de biens, equipements.
 *
 * Regles :
 *  - noms FR / AR / EN OBLIGATOIRES ; code (cle stable, base de l'identifiant deterministe) IMMUABLE apres creation, comme
 *    le parent (gouvernorat d'une ville, ville d'un quartier) ;
 *  - AUCUNE suppression : une ligne se desactive (`active`). Desactiver n'efface rien : les annonces existantes restent
 *    affichees, la ligne disparait des formulaires et filtres des NOUVELLES annonces (le nombre d'annonces concernees est
 *    renvoye a l'ecran) ; rien ne se propage aux lignes enfants ;
 *  - toute modification est auditee AVANT/APRES dans la transaction de l'action (un echec n'en laisse aucune trace) ;
 *  - ecritures serialisees par table (verrou consultatif de transaction) : deux creations simultanees ne contournent pas
 *    le controle des doublons ;
 *  - apres validation, les caches de listes de referentiels sont vides (cles `cacheKey()`), echec de cache journalise sans
 *    annuler une ecriture deja validee (le TTL court borne l'ecart).
 *
 * Lecture et ecriture en SQL (DBAL) : les entites Property\Domain restent inchangees ; les noms de table et de colonne
 * viennent du catalogue ferme ReferenceDataAdminKind, les valeurs sont toujours des parametres.
 */
#[Autoconfigure(public: true)]
class ReferenceDataAdmin
{
    public const CACHE_PREFIX = 'reference_data.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
        private readonly AuditLogger $audit,
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Cle de cache applicatif d'une liste de referentiel : les consommateurs (formulaires, filtres, accueil) qui mettent
     * ces listes en cache les rangent sous ces cles ; TOUTE modification les vide toutes (les noms d'un parent
     * s'affichent dans la liste de ses enfants).
     */
    public static function cacheKey(ReferenceDataAdminKind $kind): string
    {
        return self::CACHE_PREFIX.$kind->table();
    }

    /**
     * @return array<string, array{total: int, active: int}>
     */
    public function summary(): array
    {
        $summary = [];
        foreach (ReferenceDataAdminKind::cases() as $kind) {
            $row = $this->connection->fetchAssociative(\sprintf('SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE active) AS active FROM %s', $kind->table())) ?: ['total' => 0, 'active' => 0];
            $summary[$kind->value] = ['total' => (int) $row['total'], 'active' => (int) $row['active']];
        }

        return $summary;
    }

    public function list(ReferenceDataAdminKind $kind, ReferenceDataAdminQuery $query): ReferenceDataAdminPage
    {
        [$where, $params] = $this->filters($kind, $query);
        $from = $this->fromSql($kind);
        $whereSql = [] === $where ? '' : ' WHERE '.implode(' AND ', $where);

        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) '.$from.$whereSql, $params);
        $pages = max(1, (int) ceil($total / ReferenceDataAdminQuery::PAGE_SIZE));
        $page = min($query->page, $pages);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.$this->columnsSql($kind).' '.$from.$whereSql.' ORDER BY '.$this->orderSql($kind, $query).' LIMIT '.ReferenceDataAdminQuery::PAGE_SIZE.' OFFSET '.(($page - 1) * ReferenceDataAdminQuery::PAGE_SIZE),
            $params,
        );

        return new ReferenceDataAdminPage($this->withImpact($kind, array_map(fn (array $row): array => $this->shape($kind, $row), $rows)), $total, $page, $pages);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(ReferenceDataAdminKind $kind, string $id): ?array
    {
        $row = $this->fetchRow($kind, $id, false);

        return null === $row ? null : $this->withImpact($kind, [$this->shape($kind, $row)])[0];
    }

    /**
     * Parents proposes a la CREATION : seuls les parents ACTIFS par defaut (un referentiel desactive disparait des formulaires ;
     * le filtre de consultation les propose tous).
     *
     * @return list<array{code: string, name: array{fr: string, ar: string, en: string}}>
     */
    public function parentChoices(ReferenceDataAdminKind $kind, bool $activeOnly = true): array
    {
        $parent = $kind->parentKind();
        if (null === $parent) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT code, name_fr, name_ar, name_en FROM %s%s ORDER BY code', $parent->table(), $activeOnly ? ' WHERE active' : ''));

        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => ['fr' => (string) $row['name_fr'], 'ar' => (string) $row['name_ar'], 'en' => (string) $row['name_en']],
        ], $rows);
    }

    /**
     * @param array<string, mixed> $input code, name_fr, name_ar, name_en, parent (code du parent), category, sort_order
     *
     * @return string identifiant de la ligne creee
     *
     * @throws ReferenceDataAdminError
     */
    public function create(ReferenceDataAdminKind $kind, Uuid $actorId, array $input): string
    {
        return $this->write($kind, function () use ($kind, $actorId, $input): string {
            $code = $this->text($input, 'code');
            if ('' === $code) {
                throw ReferenceDataAdminError::codeRequired();
            }
            if (\strlen($code) > $kind->codeMaxLength() || 1 !== preg_match($kind->codePattern(), $code)) {
                throw ReferenceDataAdminError::codeInvalid($kind->codeMaxLength());
            }

            $parentId = null;
            if (null !== ($parentKind = $kind->parentKind())) {
                $parentId = $this->connection->fetchOne(\sprintf('SELECT id FROM %s WHERE code = :code AND active', $parentKind->table()), ['code' => $this->text($input, 'parent')]);
                if (false === $parentId) {
                    throw ReferenceDataAdminError::parentUnknown();
                }
            }
            $names = $this->names($input);
            $category = $kind->hasCategory() ? $this->category($input) : null;
            $sortOrder = $kind->hasSortOrder() ? $this->sortOrder($input) : null;

            $id = ReferenceId::for($kind->idKind(), $code)->toRfc4122();
            $exists = $this->connection->fetchOne(\sprintf('SELECT 1 FROM %s WHERE lower(code) = lower(:code) OR id = :id', $kind->table()), ['code' => $code, 'id' => $id]);
            if (false !== $exists) {
                throw ReferenceDataAdminError::codeDuplicate();
            }
            $this->assertNamesAreFree($kind, $names, $parentId ?: null, null, ['name_fr', 'name_ar', 'name_en']);

            $values = ['id' => $id, 'code' => $code, 'name_fr' => $names['name_fr'], 'name_ar' => $names['name_ar'], 'name_en' => $names['name_en'], 'active' => true];
            $types = ['active' => ParameterType::BOOLEAN];
            if (null !== $kind->parentColumn()) {
                $values[$kind->parentColumn()] = (string) $parentId;
            } elseif (ReferenceDataAdminKind::Region === $kind) {
                $country = $this->connection->fetchOne("SELECT id FROM country WHERE code = 'TN'");
                if (false === $country) {
                    throw new \LogicException('The reference country TN is missing.');
                }
                $values['country_id'] = (string) $country;
            }
            if (null !== $category) {
                $values['category'] = $category;
            }
            if (null !== $sortOrder) {
                $values['sort_order'] = $sortOrder;
            }

            try {
                $this->connection->insert($kind->table(), $values, $types);
            } catch (UniqueConstraintViolationException) {
                throw ReferenceDataAdminError::codeDuplicate();
            }

            $this->audit->record('admin.referential.created', $actorId, null, $kind->table(), $id, [
                'kind' => $kind->singular(),
                'ref' => $code,
                'before' => null,
                'after' => $this->snapshot($kind, $id),
            ]);

            return $id;
        });
    }

    /**
     * Modifie les noms (et, selon le referentiel, la categorie et le rang). Le code et le parent sont IMMUABLES : une
     * valeur differente est refusee, jamais ignoree en silence.
     *
     * @param array<string, mixed> $input
     *
     * @return bool vrai si quelque chose a change (sinon aucune ecriture, aucune ligne d'audit)
     *
     * @throws ReferenceDataAdminError
     */
    public function update(ReferenceDataAdminKind $kind, string $id, Uuid $actorId, array $input): bool
    {
        return $this->write($kind, function () use ($kind, $id, $actorId, $input): bool {
            $current = $this->fetchRow($kind, $id, true) ?? throw ReferenceDataAdminError::notFound();

            if (\array_key_exists('code', $input) && $this->text($input, 'code') !== (string) $current['code']) {
                throw ReferenceDataAdminError::codeImmutable();
            }
            if (null !== $kind->parentKind() && \array_key_exists('parent', $input) && $this->text($input, 'parent') !== (string) $current['parent_code']) {
                throw ReferenceDataAdminError::parentImmutable();
            }

            $names = $this->names($input);
            $changes = [];
            $changedNames = [];
            foreach ($names as $field => $value) {
                if ($value !== (string) $current[$field]) {
                    $changes[$field] = $value;
                    $changedNames[] = $field;
                }
            }
            if ($kind->hasCategory()) {
                $category = $this->category($input);
                if ($category !== (string) $current['category']) {
                    $changes['category'] = $category;
                }
            }
            if ($kind->hasSortOrder()) {
                $sortOrder = $this->sortOrder($input);
                if ($sortOrder !== (int) $current['sort_order']) {
                    $changes['sort_order'] = $sortOrder;
                }
            }
            if ([] === $changes) {
                return false;
            }

            // Doublon controle seulement sur les langues MODIFIEES : une ligne heritee d'un doublon reste corrigeable.
            $this->assertNamesAreFree($kind, $names, null !== $kind->parentColumn() ? (string) $current['parent_id'] : null, $id, $changedNames);

            $before = $this->snapshot($kind, $id);
            $assignments = implode(', ', array_map(static fn (string $column): string => $column.' = :'.$column, array_keys($changes)));
            $this->connection->executeStatement(\sprintf('UPDATE %s SET %s WHERE id = :id', $kind->table(), $assignments), $changes + ['id' => $id]);

            $this->audit->record('admin.referential.updated', $actorId, null, $kind->table(), $id, [
                'kind' => $kind->singular(),
                'ref' => (string) $current['code'],
                'before' => $before,
                'after' => $this->snapshot($kind, $id),
            ]);

            return true;
        });
    }

    /**
     * Active ou desactive une ligne. Ne supprime ni ne modifie jamais autre chose : annonces, biens et lignes enfants
     * sont intacts.
     *
     * @return bool vrai si l'etat a change
     *
     * @throws ReferenceDataAdminError
     */
    public function setActive(ReferenceDataAdminKind $kind, string $id, bool $active, Uuid $actorId): bool
    {
        return $this->write($kind, function () use ($kind, $id, $active, $actorId): bool {
            $current = $this->fetchRow($kind, $id, true) ?? throw ReferenceDataAdminError::notFound();
            if ($active === (bool) $current['active']) {
                return false;
            }

            $before = $this->snapshot($kind, $id);
            $this->connection->executeStatement(\sprintf('UPDATE %s SET active = :active WHERE id = :id', $kind->table()), ['active' => $active, 'id' => $id], ['active' => ParameterType::BOOLEAN]);

            $impact = $this->impact($kind, [$id])[$id] ?? ['properties' => 0, 'listings' => 0];
            $this->audit->record($active ? 'admin.referential.activated' : 'admin.referential.deactivated', $actorId, null, $kind->table(), $id, [
                'kind' => $kind->singular(),
                'ref' => (string) $current['code'],
                'before' => $before,
                'after' => $this->snapshot($kind, $id),
                'properties' => $impact['properties'],
                'listings' => $impact['listings'],
            ]);

            return true;
        });
    }

    /**
     * Biens qui referencent chaque ligne et annonces PUBLIEES (non expirees, meme predicat que le site public) concernees.
     * Une requete groupee pour toute la page (nombre de requetes constant).
     *
     * @param list<string> $ids
     *
     * @return array<string, array{properties: int, listings: int}>
     */
    public function impact(ReferenceDataAdminKind $kind, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        [$reference, $from] = match ($kind) {
            ReferenceDataAdminKind::Type => ['p.type_id', 'FROM property p'],
            ReferenceDataAdminKind::City => ['p.city_id', 'FROM property p'],
            ReferenceDataAdminKind::District => ['p.district_id', 'FROM property p'],
            ReferenceDataAdminKind::Region => ['c.region_id', 'FROM property p JOIN city c ON c.id = p.city_id'],
            ReferenceDataAdminKind::Amenity => ['pa.amenity_id', 'FROM property_amenity pa JOIN property p ON p.id = pa.property_id'],
        };
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.$reference.' AS ref, COUNT(DISTINCT p.id) AS properties, '
            ."COUNT(l.id) FILTER (WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :now) AS listings "
            .$from.' LEFT JOIN listing l ON l.property_id = p.id WHERE '.$reference.' IN (:ids) GROUP BY '.$reference,
            ['ids' => $ids, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            ['ids' => ArrayParameterType::STRING],
        );

        $impact = array_fill_keys($ids, ['properties' => 0, 'listings' => 0]);
        foreach ($rows as $row) {
            $impact[strtolower((string) $row['ref'])] = ['properties' => (int) $row['properties'], 'listings' => (int) $row['listings']];
        }

        return $impact;
    }

    /**
     * @param \Closure(): mixed $work
     */
    private function write(ReferenceDataAdminKind $kind, \Closure $work): mixed
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['admin.referentials:'.$kind->table()]);
            $result = $work();
            $this->entityManager->flush();
            $this->connection->commit();
        } catch (ReferenceDataAdminError $refused) {
            // Refus metier : rien n'est ecrit (ni donnee ni audit), l'EntityManager reste utilisable pour reafficher l'ecran.
            $this->connection->rollBack();

            throw $refused;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->entityManager->close();

            throw $error;
        }

        if (false !== $result) { // un envoi sans effet ne vide aucun cache
            $this->invalidateCaches();
        }

        return $result;
    }

    private function invalidateCaches(): void
    {
        try {
            $this->cache->deleteItems(array_map(self::cacheKey(...), ReferenceDataAdminKind::cases()));
        } catch (\Throwable $error) {
            $this->logger->error('Reference data caches could not be cleared: the short TTL bounds the gap.', ['exception' => $error]);
        }
    }

    /**
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function filters(ReferenceDataAdminKind $kind, ReferenceDataAdminQuery $query): array
    {
        $where = [];
        $params = [];
        if ('active' === $query->status) {
            $where[] = 't.active';
        } elseif ('inactive' === $query->status) {
            $where[] = 'NOT t.active';
        }
        if ('' !== $query->search) {
            $like = '%'.addcslashes($query->search, '\\%_').'%';
            $where[] = '(t.code ILIKE :q OR t.name_fr ILIKE :q OR t.name_ar ILIKE :q OR t.name_en ILIKE :q)';
            $params['q'] = $like;
        }
        if ('' !== $query->parent && null !== $kind->parentKind()) {
            $where[] = 'p.code = :parent';
            $params['parent'] = $query->parent;
        }
        if ('' !== $query->category && $kind->hasCategory()) {
            $where[] = 't.category = :category';
            $params['category'] = $query->category;
        }

        return [$where, $params];
    }

    private function fromSql(ReferenceDataAdminKind $kind): string
    {
        $parent = $kind->parentKind();

        return 'FROM '.$kind->table().' t'.(null === $parent ? '' : ' JOIN '.$parent->table().' p ON p.id = t.'.$kind->parentColumn());
    }

    private function columnsSql(ReferenceDataAdminKind $kind): string
    {
        $columns = 't.id, t.code, t.name_fr, t.name_ar, t.name_en, t.active';
        if ($kind->hasSortOrder()) {
            $columns .= ', t.sort_order';
        }
        if ($kind->hasCategory()) {
            $columns .= ', t.category';
        }
        if (null !== $kind->parentKind()) {
            $columns .= ', t.'.$kind->parentColumn().' AS parent_id, p.code AS parent_code, p.name_fr AS parent_name_fr, p.name_ar AS parent_name_ar, p.name_en AS parent_name_en';
        }

        return $columns;
    }

    private function orderSql(ReferenceDataAdminKind $kind, ReferenceDataAdminQuery $query): string
    {
        $direction = 'desc' === $query->direction ? 'DESC' : 'ASC';
        $column = match ($query->sort) {
            'name' => 't.name_'.$query->locale,
            'active' => 't.active',
            'sort_order' => $kind->hasSortOrder() ? 't.sort_order' : 't.code',
            default => 't.code',
        };

        return $column.' '.$direction.', t.code ASC';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(ReferenceDataAdminKind $kind, string $id, bool $lock): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        // FOR UPDATE ne s'applique pas aux lignes d'une jointure externe ; le parent est joint en INNER et verrouille sur t seulement.
        $row = $this->connection->fetchAssociative(
            'SELECT '.$this->columnsSql($kind).' '.$this->fromSql($kind).' WHERE t.id = :id'.($lock ? ' FOR UPDATE OF t' : ''),
            ['id' => $id],
        );

        return false === $row ? null : $row;
    }

    /**
     * Etat d'une ligne tel qu'il est journalise (avant/apres).
     *
     * @return array<string, mixed>
     */
    private function snapshot(ReferenceDataAdminKind $kind, string $id): array
    {
        $row = $this->fetchRow($kind, $id, false) ?? throw ReferenceDataAdminError::notFound();
        $snapshot = ['name_fr' => (string) $row['name_fr'], 'name_ar' => (string) $row['name_ar'], 'name_en' => (string) $row['name_en'], 'active' => (bool) $row['active']];
        if ($kind->hasCategory()) {
            $snapshot['category'] = (string) $row['category'];
        }
        if ($kind->hasSortOrder()) {
            $snapshot['sort_order'] = (int) $row['sort_order'];
        }
        if (null !== $kind->parentKind()) {
            $snapshot['parent'] = (string) $row['parent_code'];
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function shape(ReferenceDataAdminKind $kind, array $row): array
    {
        $shaped = [
            'id' => strtolower((string) $row['id']),
            'code' => (string) $row['code'],
            'name' => ['fr' => (string) $row['name_fr'], 'ar' => (string) $row['name_ar'], 'en' => (string) $row['name_en']],
            'active' => (bool) $row['active'],
            'sortOrder' => $kind->hasSortOrder() ? (int) $row['sort_order'] : null,
            'category' => $kind->hasCategory() ? (string) $row['category'] : null,
            'parentCode' => null,
            'parentName' => null,
            'properties' => 0,
            'listings' => 0,
        ];
        if (null !== $kind->parentKind()) {
            $shaped['parentCode'] = (string) $row['parent_code'];
            $shaped['parentName'] = ['fr' => (string) $row['parent_name_fr'], 'ar' => (string) $row['parent_name_ar'], 'en' => (string) $row['parent_name_en']];
        }

        return $shaped;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withImpact(ReferenceDataAdminKind $kind, array $rows): array
    {
        $impact = $this->impact($kind, array_map(static fn (array $row): string => (string) $row['id'], $rows));
        foreach ($rows as $i => $row) {
            $rows[$i]['properties'] = $impact[$row['id']]['properties'] ?? 0;
            $rows[$i]['listings'] = $impact[$row['id']]['listings'] ?? 0;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return \is_string($value) ? trim($value) : '';
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{name_fr: string, name_ar: string, name_en: string}
     */
    private function names(array $input): array
    {
        $names = [];
        foreach (['name_fr', 'name_ar', 'name_en'] as $field) {
            $value = $this->text($input, $field);
            if ('' === $value) {
                throw ReferenceDataAdminError::nameRequired($field);
            }
            if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 160 || 1 === preg_match('/[[:cntrl:]]/u', $value)) {
                throw ReferenceDataAdminError::nameInvalid($field);
            }
            $names[$field] = $value;
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function category(array $input): string
    {
        $category = $this->text($input, 'category');
        if (!\in_array($category, ReferenceDataAdminKind::categories(), true)) {
            throw ReferenceDataAdminError::categoryInvalid();
        }

        return $category;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function sortOrder(array $input): int
    {
        $raw = $this->text($input, 'sort_order');
        if ('' === $raw) {
            return 0;
        }
        if (1 !== preg_match('/^[0-9]{1,5}$/D', $raw) || (int) $raw > 32767) {
            throw ReferenceDataAdminError::sortInvalid();
        }

        return (int) $raw;
    }

    /**
     * Un meme nom (a la casse ppres) dans la meme langue ne peut pas servir deux lignes du meme perimetre : tout le
     * referentiel, ou la meme region (villes), ou la meme ville (quartiers).
     *
     * @param array<string, string> $names
     * @param list<string>          $fields langues a controler
     */
    private function assertNamesAreFree(ReferenceDataAdminKind $kind, array $names, ?string $parentId, ?string $selfId, array $fields): void
    {
        foreach ($fields as $field) {
            $sql = \sprintf('SELECT 1 FROM %s t WHERE lower(t.%s) = lower(:name)', $kind->table(), $field);
            $params = ['name' => $names[$field]];
            if (null !== $kind->parentColumn() && null !== $parentId) {
                $sql .= ' AND t.'.$kind->parentColumn().' = :parent';
                $params['parent'] = $parentId;
            }
            if (null !== $selfId) {
                $sql .= ' AND t.id <> :self';
                $params['self'] = $selfId;
            }
            if (false !== $this->connection->fetchOne($sql.' LIMIT 1', $params)) {
                throw ReferenceDataAdminError::nameDuplicate($field);
            }
        }
    }
}
