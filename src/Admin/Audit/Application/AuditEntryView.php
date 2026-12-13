<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

/**
 * Ligne d'audit PRETE A AFFICHER. L'adresse IP n'y figure que si l'appelant y a droit (permission admin.audit.view_ip) :
 * sans elle la valeur n'est jamais transmise au gabarit. Le contexte est du texte brut (JSON), echappe par Twig.
 */
final readonly class AuditEntryView
{
    public function __construct(
        public string $id,
        public \DateTimeImmutable $occurredAt,
        public string $action,
        public ?string $actorId,
        public ?string $organizationId,
        public ?string $subjectType,
        public ?string $subjectId,
        public string $context,
        public ?string $ipAddress,
    ) {
    }
}
