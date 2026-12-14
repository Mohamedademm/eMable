<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use Doctrine\DBAL\Connection;

/**
 * Lecture seule de la liste des comptes (L3-g) : requete parametree (aucune valeur interpolee), colonnes limitees (jamais
 * le mot de passe, le secret TOTP ni les codes de secours), tri fixe (plus recents d'abord), pagination par pages de 25.
 * Perimetre GLOBAL (plateforme) : le filtre d'organisation ne s'applique pas a la table des comptes.
 */
#[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
class UserDirectory
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function search(UserFilter $filter): array
    {
        [$where, $params] = $this->conditions($filter);
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM app_user u'.$where, $params);
        $pages = max(1, (int) ceil($total / UserFilter::PER_PAGE));
        $page = min($filter->page, $pages);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.email, u.display_name, u.roles, u.verified_at, u.closed_at, u.suspended_at, u.created_at, '
            .'(u.totp_enabled_at IS NOT NULL) AS mfa_enabled FROM app_user u'
            .$where.' ORDER BY u.created_at DESC, u.id DESC LIMIT '.UserFilter::PER_PAGE.' OFFSET '.(($page - 1) * UserFilter::PER_PAGE),
            $params,
        );

        return ['rows' => array_map(self::present(...), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, u.email, u.display_name, u.roles, u.verified_at, u.closed_at, u.suspended_at, u.created_at, u.locale, '
            .'(u.totp_enabled_at IS NOT NULL) AS mfa_enabled FROM app_user u WHERE u.id = :id',
            ['id' => $id],
        );

        return false === $row ? null : self::present($row);
    }

    /**
     * Dernieres actions d'administration sur ce compte (journal d'audit) : action, date, AUTEUR (nom affiche, a defaut
     * l'adresse, jamais un identifiant) et MOTIF quand ils existent. Jamais d'adresse IP. Le motif est un texte saisi par
     * un administrateur : il est borne ici et echappe a l'affichage.
     *
     * @return list<array{action: string, occurredAt: string, actor: ?string, reason: ?string}>
     */
    public function recentAdminActions(string $id, int $limit = 10): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.action, a.occurred_at, COALESCE(NULLIF(actor.display_name, \'\'), actor.email) AS actor_name, a.context::jsonb ->> \'reason\' AS reason '
            .'FROM audit_log a LEFT JOIN app_user actor ON actor.id = a.actor_id '
            ."WHERE a.subject_type = 'user' AND a.subject_id = :id AND a.action LIKE 'admin.user.%' "
            .'ORDER BY a.occurred_at DESC, a.id DESC LIMIT '.max(1, min(50, $limit)),
            ['id' => $id],
        );

        return array_map(static fn (array $row): array => [
            'action' => (string) $row['action'],
            'occurredAt' => (string) $row['occurred_at'],
            'actor' => null === $row['actor_name'] ? null : (string) $row['actor_name'],
            'reason' => null === $row['reason'] || '' === trim((string) $row['reason']) ? null : mb_substr((string) $row['reason'], 0, 500),
        ], $rows);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function conditions(UserFilter $filter): array
    {
        $where = [];
        $params = [];

        if ('' !== $filter->query) {
            // Recherche par fragment d'adresse ou de nom ; les jokers LIKE saisis sont neutralises.
            $where[] = "(u.email ILIKE :q ESCAPE '|' OR u.display_name ILIKE :q ESCAPE '|')";
            $params['q'] = '%'.strtr($filter->query, ['|' => '||', '%' => '|%', '_' => '|_']).'%';
        }
        if (null !== $filter->role) {
            if (UserFilter::ROLE_NONE === $filter->role) {
                $where[] = "u.roles::jsonb = '[]'::jsonb";
            } else {
                $where[] = 'u.roles::jsonb @> CAST(:role AS jsonb)';
                $params['role'] = json_encode([$filter->role], \JSON_THROW_ON_ERROR);
            }
        }
        $where[] = match ($filter->status) {
            'active' => 'u.closed_at IS NULL AND u.suspended_at IS NULL AND u.verified_at IS NOT NULL',
            'suspended' => 'u.closed_at IS NULL AND u.suspended_at IS NOT NULL',
            'closed' => 'u.closed_at IS NOT NULL',
            'pending' => 'u.closed_at IS NULL AND u.verified_at IS NULL',
            default => 'TRUE',
        };

        return [' WHERE '.implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $roles = json_decode((string) $row['roles'], true, 8, \JSON_THROW_ON_ERROR);
        $status = match (true) {
            null !== $row['closed_at'] => 'closed',
            null !== $row['suspended_at'] => 'suspended',
            null === $row['verified_at'] => 'pending',
            default => 'active',
        };

        return [
            'id' => strtolower((string) $row['id']),
            'email' => (string) $row['email'],
            'displayName' => $row['display_name'],
            'roles' => \is_array($roles) ? array_values(array_filter($roles, \is_string(...))) : [],
            'status' => $status,
            'mfaEnabled' => (bool) $row['mfa_enabled'],
            'createdAt' => (string) $row['created_at'],
            'locale' => isset($row['locale']) ? (string) $row['locale'] : null,
        ];
    }
}
