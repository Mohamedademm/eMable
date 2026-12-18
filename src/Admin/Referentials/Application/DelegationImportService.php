<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Admin\Referentials\Domain\ImportBatch;
use App\Admin\Referentials\Domain\ImportError;
use App\Admin\Referentials\Domain\ImportStatus;
use App\Identity\Domain\User;
use App\Property\Domain\ReferenceId;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Import des delegations (villes d'un gouvernorat, L3-h) : APERCU -> VALIDATION -> CONFIRMATION.
 *
 *  1. preview() controle le fichier (extension, taille, contenu texte), l'analyse sans rien ecrire dans les referentiels et
 *     enregistre un ImportBatch + ses ImportError. Un fichier refuse ou en erreur donne un lot "invalid" (rapport par ligne).
 *  2. apply() ne confirme que un lot "previewed" : le fichier CONSERVE est reanalyse (la base a pu bouger), puis les
 *     lignes sont ecrites en UNE transaction. Idempotent : identifiants deterministes (UUID v5 du code) et ON CONFLICT
 *     (code) DO UPDATE des seuls noms ; rejouer le meme fichier ne cree aucun doublon. Un lot ne s'applique qu'une fois
 *     (verrou de la ligne du lot).
 * Aucune ecriture dans region/city/district avant la confirmation ; les villes absentes du fichier ne sont jamais touchees.
 */
#[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
class DelegationImportService
{
    public const MAX_BYTES = 2_097_152; // 2 Mo
    public const UPLOADS_PER_HOUR = 10;
    public const FILE_NAME_MAX = 120;
    /** Duree de vie d'un apercu non confirme (son fichier est conserve jusque-la) : 24 h. */
    public const PREVIEW_TTL_SECONDS = 86_400;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
        private readonly DelegationCsvAnalyzer $analyzer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param string $clientName nom annonce par le navigateur (libelle SEUL, jamais un chemin)
     * @param string $path       fichier temporaire reçu (jamais lu s'il depasse la limite)
     */
    public function preview(User $actor, string $clientName, string $path, ?int $uploadError = null): ImportBatch
    {
        $this->purgeExpiredPreviews($actor);

        // Controle du quota ET insertion du lot dans UNE transaction, sous verrou consultatif propre a l'utilisateur :
        // deux envois simultanes ne passent plus tous les deux sous le plafond (verifier puis inserer n'etait pas atomique).
        $this->connection->beginTransaction();
        try {
            $this->connection->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::quotaLockKey($actor)]);
            $this->assertQuota($actor);
            $batch = $this->recordPreview($actor, $clientName, $path, $uploadError);
            $this->connection->commit();
        } catch (ImportFailure $refused) {
            // Quota depasse : rien n'a ete persiste, l'EntityManager reste utilisable.
            $this->connection->rollBack();

            throw $refused;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->entityManager->close();

            throw $error;
        }

        return $batch;
    }

    /**
     * Cle du verrou consultatif de transaction qui serialise les envois d'un meme utilisateur (publique : les tests la
     * prennent depuis une seconde connexion pour prouver que preview() attend).
     */
    public static function quotaLockKey(User $actor): string
    {
        return 'admin.import.quota:'.$actor->getId()->toRfc4122();
    }

    private function recordPreview(User $actor, string $clientName, string $path, ?int $uploadError): ImportBatch
    {
        $now = $this->clock->now();
        $size = false === ($measured = @filesize($path)) ? -1 : $measured;
        $content = null;
        $fileError = null;
        if (null !== $uploadError && \UPLOAD_ERR_OK !== $uploadError) {
            $fileError = \UPLOAD_ERR_INI_SIZE === $uploadError || \UPLOAD_ERR_FORM_SIZE === $uploadError ? 'file.too_large' : 'file.upload_failed';
        } elseif (1 !== preg_match('/\.csv\z/i', $clientName)) {
            $fileError = 'file.bad_extension';
        } elseif ($size > self::MAX_BYTES) {
            $fileError = 'file.too_large';
        } elseif ($size <= 0) {
            $fileError = 'file.empty';
        } else {
            $content = (string) file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if (\strlen($content) > self::MAX_BYTES) {
                $fileError = 'file.too_large';
                $content = null;
            }
        }

        $batch = new ImportBatch(ImportBatch::KIND_DELEGATIONS, self::label($clientName), hash('sha256', $content ?? ''), $actor, $now);
        $this->entityManager->persist($batch);

        if (null === $content) {
            $this->entityManager->persist(new ImportError($batch, 0, null, $fileError ?? 'file.upload_failed', null));
            $batch->markRefused(1);
        } else {
            $analysis = $this->analyze($content);
            foreach ($analysis->errors as $error) {
                $this->entityManager->persist(new ImportError($batch, $error['line'], $error['field'], $error['code'], $error['value']));
            }
            $batch->recordAnalysis($analysis->totalRows, $analysis->new, $analysis->updated, $analysis->unchanged, $analysis->errorCount, $content);
        }

        $this->audit->record('admin.import.previewed', $actor->getId(), null, 'import_batch', $batch->getId()->toRfc4122(), [
            'kind' => $batch->getKind(),
            'status' => $batch->getStatus()->value,
            'rows' => $batch->getTotalRows(),
            'errors' => $batch->getErrorCount(),
        ]);
        $this->entityManager->flush();

        return $batch;
    }

    /**
     * Confirme un lot "previewed" : relit le fichier conserve, reverifie, ecrit en une transaction.
     *
     * @return array{new: int, updated: int, unchanged: int}
     */
    public function apply(User $actor, ImportBatch $batch): array
    {
        // Un apercu trop ancien n'est plus confirmable : son fichier est purge (hors transaction, pour que le refus ci-dessous
        // ne defasse pas la purge) et le lot est vu "cancelled" apres le verrou.
        $this->purgeExpiredPreviews($actor);

        $this->connection->beginTransaction();
        try {
            // Verrou de la ligne du lot : deux confirmations simultanees se serialisent, la seconde voit "applied".
            $this->entityManager->refresh($batch, LockMode::PESSIMISTIC_WRITE);
            $content = $batch->getPayload();
            if (ImportStatus::Previewed !== $batch->getStatus() || null === $content) {
                throw ImportFailure::notConfirmable();
            }

            $analysis = $this->analyze($content);
            if (!$analysis->isValid()) {
                throw ImportFailure::stale();
            }

            $regionIds = [];
            foreach ($this->connection->fetchAllAssociative('SELECT code, id FROM region') as $region) {
                $regionIds[(string) $region['code']] = (string) $region['id'];
            }
            foreach ($analysis->rows as $row) {
                if ('unchanged' === $row['effect']) {
                    continue;
                }
                $this->connection->executeStatement(
                    'INSERT INTO city (id, region_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?) '
                    .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                    [
                        ReferenceId::for('city', $row['code'])->toRfc4122(),
                        $regionIds[$row['region']] ?? throw ImportFailure::stale(),
                        $row['code'],
                        $row['fr'],
                        $row['ar'],
                        $row['en'],
                    ],
                );
            }

            $batch->markApplied($this->clock->now());
            $this->audit->record('admin.import.applied', $actor->getId(), null, 'import_batch', $batch->getId()->toRfc4122(), [
                'kind' => $batch->getKind(),
                'created' => $analysis->new,
                'updated' => $analysis->updated,
                'unchanged' => $analysis->unchanged,
            ]);
            $this->entityManager->flush();
            $this->connection->commit();
        } catch (ImportFailure $refused) {
            // Refus metier avant toute ecriture de referentiel : on annule la transaction, l'EntityManager reste utilisable.
            $this->connection->rollBack();

            throw $refused;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->entityManager->close();

            throw $error;
        }

        return ['new' => $analysis->new, 'updated' => $analysis->updated, 'unchanged' => $analysis->unchanged];
    }

    public function cancel(User $actor, ImportBatch $batch): void
    {
        // Meme verrou de ligne que apply() : une annulation lue avant une confirmation concurrente ne doit pas ecraser "applied".
        $this->connection->beginTransaction();
        try {
            $this->entityManager->refresh($batch, LockMode::PESSIMISTIC_WRITE);
            if (ImportStatus::Previewed !== $batch->getStatus()) {
                throw ImportFailure::notConfirmable();
            }
            $batch->markCancelled();
            $this->audit->record('admin.import.cancelled', $actor->getId(), null, 'import_batch', $batch->getId()->toRfc4122(), ['kind' => $batch->getKind()]);
            $this->entityManager->flush();
            $this->connection->commit();
        } catch (ImportFailure $refused) {
            $this->connection->rollBack();

            throw $refused;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->entityManager->close();

            throw $error;
        }
    }

    /**
     * Extrait des lignes valides d'un lot en attente (relues dans le fichier conserve) pour l'ecran d'apercu.
     *
     * @return list<array{line: int, region: string, code: string, fr: string, ar: string, en: string, effect: string}>
     */
    public function sampleRows(ImportBatch $batch, int $limit): array
    {
        $content = $batch->getPayload();
        if (ImportStatus::Previewed !== $batch->getStatus() || null === $content) {
            return [];
        }

        return \array_slice($this->analyze($content)->rows, 0, max(0, $limit));
    }

    private function analyze(string $content): DelegationAnalysis
    {
        $regions = [];
        foreach ($this->connection->fetchFirstColumn('SELECT code FROM region') as $code) {
            $regions[(string) $code] = true;
        }

        $codes = $this->candidateCodes($content);
        $existing = [];
        $collisions = [];
        if ([] !== $codes) {
            // Identifiant deterministe (UUID v5 du code) deja occupe par une ville d'un AUTRE code : l'insertion violerait la cle primaire.
            $idToCode = [];
            foreach ($codes as $code) {
                $idToCode[ReferenceId::for('city', $code)->toRfc4122()] = $code;
            }
            $owners = $this->connection->fetchAllAssociative(
                'SELECT id, code FROM city WHERE id IN (:ids)',
                ['ids' => array_keys($idToCode)],
                ['ids' => ArrayParameterType::STRING],
            );
            foreach ($owners as $owner) {
                $wanted = $idToCode[strtolower((string) $owner['id'])] ?? null;
                if (null !== $wanted && (string) $owner['code'] !== $wanted) {
                    $collisions[$wanted] = (string) $owner['code'];
                }
            }

            $rows = $this->connection->fetchAllAssociative(
                'SELECT c.code, r.code AS region, c.name_fr, c.name_ar, c.name_en FROM city c JOIN region r ON r.id = c.region_id WHERE c.code IN (:codes)',
                ['codes' => $codes],
                ['codes' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $existing[(string) $row['code']] = [
                    'region' => (string) $row['region'],
                    'fr' => (string) $row['name_fr'],
                    'ar' => (string) $row['name_ar'],
                    'en' => (string) $row['name_en'],
                ];
            }
        }

        return $this->analyzer->analyze($content, $regions, $existing, $collisions);
    }

    /**
     * Codes de ville du fichier (deuxieme colonne), pour ne lire en base que les villes concernees.
     *
     * @return list<string>
     */
    private function candidateCodes(string $content): array
    {
        $codes = [];
        foreach (explode("\n", $content, DelegationCsvAnalyzer::MAX_ROWS + 3) as $i => $line) {
            if (0 === $i || '' === trim($line) || \strlen($line) > DelegationCsvAnalyzer::MAX_LINE_BYTES) {
                continue;
            }
            $cells = str_getcsv(rtrim($line, "\r"), ',', '"', '');
            $code = trim((string) ($cells[1] ?? ''));
            if ('' !== $code && \strlen($code) <= DelegationCsvAnalyzer::CODE_MAX && mb_check_encoding($code, 'UTF-8')) {
                $codes[$code] = $code;
            }
        }

        return array_values($codes);
    }

    /**
     * Un apercu non confirme garde le fichier ; passe PREVIEW_TTL_SECONDS il est abandonne : fichier efface, lot "cancelled"
     * (jamais plus confirmable). Appelee a chaque envoi et a chaque confirmation, hors transaction metier.
     */
    private function purgeExpiredPreviews(User $actor): void
    {
        $cutoff = $this->clock->now()->modify('-'.self::PREVIEW_TTL_SECONDS.' seconds');
        $purged = $this->connection->executeStatement(
            "UPDATE import_batch SET status = 'cancelled', payload = NULL WHERE status = 'previewed' AND created_at < :cutoff",
            ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );
        if ($purged > 0) {
            $this->audit->record('admin.import.expired', $actor->getId(), null, 'import_batch', null, ['purged' => $purged]);
            $this->entityManager->flush();
        }
    }

    private function assertQuota(User $actor): void
    {
        $since = $this->clock->now()->modify('-1 hour');
        $recent = $this->connection->fetchFirstColumn(
            'SELECT created_at FROM import_batch WHERE uploaded_by_id = :user AND created_at >= :since ORDER BY created_at ASC',
            ['user' => $actor->getId()->toRfc4122(), 'since' => $since->format('Y-m-d H:i:s')],
        );
        if (\count($recent) >= self::UPLOADS_PER_HOUR) {
            $oldest = new \DateTimeImmutable((string) $recent[0]);
            throw ImportFailure::quotaExceeded(max(1, $oldest->modify('+1 hour')->getTimestamp() - $this->clock->now()->getTimestamp()));
        }
    }

    /**
     * Libelle d'affichage : base du nom, caracteres sans risque seulement (jamais un chemin ni du balisage).
     */
    private static function label(string $clientName): string
    {
        $base = basename(str_replace('\\', '/', $clientName));
        $clean = (string) preg_replace('/[^A-Za-z0-9._ \-]/', '_', $base);

        return '' === trim($clean, '._ ') ? 'import.csv' : mb_substr($clean, 0, self::FILE_NAME_MAX);
    }
}
