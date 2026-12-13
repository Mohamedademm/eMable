<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use App\Identity\Domain\RoleCatalog;

/**
 * Filtres de la liste des comptes (L3-g), tous BORNES : une valeur inconnue est ignoree, jamais interpolee dans la requete.
 */
final readonly class UserFilter
{
    public const PER_PAGE = 25;
    public const MAX_PAGE = 10000;
    public const QUERY_MAX = 100;

    public const ROLE_NONE = 'none';
    public const STATUSES = ['active', 'suspended', 'closed', 'pending'];

    public function __construct(
        public string $query = '',
        public ?string $role = null,
        public ?string $status = null,
        public int $page = 1,
    ) {
    }

    /**
     * @param array<string, mixed> $input paramètres de requete (chaine de requete) non fiables
     */
    public static function fromInput(array $input): self
    {
        $query = isset($input['q']) && \is_string($input['q']) ? mb_substr(trim($input['q']), 0, self::QUERY_MAX) : '';
        $role = isset($input['role']) && \is_string($input['role']) ? $input['role'] : null;
        if (null !== $role && self::ROLE_NONE !== $role && !RoleCatalog::isPlatformRole($role)) {
            $role = null;
        }
        $status = isset($input['status']) && \is_string($input['status']) && \in_array($input['status'], self::STATUSES, true) ? $input['status'] : null;
        $page = isset($input['page']) && \is_string($input['page']) && ctype_digit($input['page']) ? (int) $input['page'] : 1;

        return new self($query, $role, $status, max(1, min(self::MAX_PAGE, $page)));
    }
}
