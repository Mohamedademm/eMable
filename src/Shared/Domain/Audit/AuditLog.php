<?php

declare(strict_types=1);

namespace App\Shared\Domain\Audit;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Journal d'audit append-only (L1-c). Aucune modification possible :
 * entite en lecture seule cote ORM ET trigger PostgreSQL refusant UPDATE/DELETE/TRUNCATE.
 * Pas de cle etrangere : une ligne d'audit survit a l'anonymisation ou a la suppression
 * de l'acteur et de l'organisation (une FK ON DELETE SET NULL declencherait un UPDATE refuse).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(name: 'idx_audit_log_org_time', columns: ['organization_id', 'occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_actor_time', columns: ['actor_id', 'occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_action', columns: ['action'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /**
     * @param array<string, mixed> $context donnees deja expurgees (voir AuditLogger)
     */
    public function __construct(
        #[ORM\Column(length: 100)]
        private string $action,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $occurredAt,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $actorId = null,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $organizationId = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $subjectType = null,
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $subjectId = null,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        private array $context = [],
        #[ORM\Column(length: 45, nullable: true)]
        private ?string $ipAddress = null,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActorId(): ?Uuid
    {
        return $this->actorId;
    }

    public function getOrganizationId(): ?Uuid
    {
        return $this->organizationId;
    }

    public function getSubjectType(): ?string
    {
        return $this->subjectType;
    }

    public function getSubjectId(): ?string
    {
        return $this->subjectId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }
}
