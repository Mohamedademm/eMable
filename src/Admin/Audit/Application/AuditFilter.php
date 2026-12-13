<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Criteres de consultation du journal d'audit (tous optionnels, combines par ET).
 */
final readonly class AuditFilter
{
    public const OUTCOME_FAILURE = 'failure';
    public const OUTCOME_SUCCESS = 'success';

    /**
     * @param ?string             $action  prefixe d'action (ex. "identity.login")
     * @param ?string             $outcome AuditFilter::OUTCOME_* : deduit du suffixe de l'action (le journal n'a pas de colonne « resultat »)
     * @param ?\DateTimeImmutable $from    inclus
     * @param ?\DateTimeImmutable $until   exclu
     */
    public function __construct(
        public ?Uuid $actorId = null,
        public ?string $action = null,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $until = null,
        public ?string $outcome = null,
    ) {
    }
}
