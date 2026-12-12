<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\Organization;

/**
 * Espace de travail du selecteur proprietaire/agence : "moi" (particulier) ou une agence.
 */
final readonly class WorkspaceScope
{
    public const ME = 'me';

    public function __construct(
        /** "me" ou l'identifiant (UUID) de l'agence. */
        public string $key,
        public ?Organization $organization,
    ) {
    }

    public function isPersonal(): bool
    {
        return null === $this->organization;
    }
}
