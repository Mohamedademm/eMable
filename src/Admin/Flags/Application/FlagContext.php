<?php

declare(strict_types=1);

namespace App\Admin\Flags\Application;

/**
 * Contexte d'evaluation d'un drapeau : organisation, roles et pays de la requete en cours (tous optionnels).
 */
final readonly class FlagContext
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public ?string $organizationId = null,
        public array $roles = [],
        public ?string $country = null,
    ) {
    }
}
