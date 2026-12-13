<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Domain;

use App\Identity\Domain\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Lot d'import de referentiel (cahier §9, L3-h). Le fichier valide est conserve (payload) JUSQU'A la confirmation
 * pour que l'application des lignes relise exactement ce qui a ete previsualise (jamais un second envoi du navigateur) ;
 * il est efface a l'application ou a l'annulation. Le nom de fichier n'est qu'un libelle (jamais un chemin).
 */
#[ORM\Entity]
#[ORM\Table(name: 'import_batch')]
#[ORM\Index(name: 'idx_import_batch_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_import_batch_uploader_time', columns: ['uploaded_by_id', 'created_at'])]
class ImportBatch
{
    public const KIND_DELEGATIONS = 'delegations';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20, enumType: ImportStatus::class)]
    private ImportStatus $status = ImportStatus::Invalid;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $payload = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $totalRows = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $newRows = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $updatedRows = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $unchangedRows = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $errorCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $appliedAt = null;

    public function __construct(
        #[ORM\Column(length: 30)]
        private string $kind,
        #[ORM\Column(length: 120)]
        private string $fileName,
        #[ORM\Column(length: 64)]
        private string $fileHash,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $uploadedBy,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getFileHash(): string
    {
        return $this->fileHash;
    }

    public function getUploadedBy(): ?User
    {
        return $this->uploadedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): ImportStatus
    {
        return $this->status;
    }

    public function getPayload(): ?string
    {
        return $this->payload;
    }

    public function getTotalRows(): int
    {
        return $this->totalRows;
    }

    public function getNewRows(): int
    {
        return $this->newRows;
    }

    public function getUpdatedRows(): int
    {
        return $this->updatedRows;
    }

    public function getUnchangedRows(): int
    {
        return $this->unchangedRows;
    }

    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    public function getAppliedAt(): ?\DateTimeImmutable
    {
        return $this->appliedAt;
    }

    /**
     * Resultat de l'analyse : un lot sans erreur est "previewed" (et garde le fichier), sinon "invalid" (fichier efface).
     */
    public function recordAnalysis(int $total, int $new, int $updated, int $unchanged, int $errors, string $payload): void
    {
        $this->totalRows = $total;
        $this->newRows = $new;
        $this->updatedRows = $updated;
        $this->unchangedRows = $unchanged;
        $this->errorCount = $errors;
        if (0 === $errors) {
            $this->status = ImportStatus::Previewed;
            $this->payload = $payload;
        } else {
            $this->status = ImportStatus::Invalid;
            $this->payload = null;
        }
    }

    public function markRefused(int $errors): void
    {
        $this->status = ImportStatus::Invalid;
        $this->errorCount = $errors;
        $this->payload = null;
    }

    public function markApplied(\DateTimeImmutable $at): void
    {
        $this->status = ImportStatus::Applied;
        $this->appliedAt = $at;
        $this->payload = null;
    }

    public function markCancelled(): void
    {
        $this->status = ImportStatus::Cancelled;
        $this->payload = null;
    }
}
