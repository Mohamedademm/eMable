<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Erreur d'une ligne d'un lot (cahier §9). Ligne 0 = erreur de fichier (taille, extension, encodage...). `value` est
 * un extrait BRUT de la cellule fautive (200 caracteres au plus) : echappe a l'affichage par Twig et neutralise
 * (CsvCell) a l'export du rapport.
 */
#[ORM\Entity]
#[ORM\Table(name: 'import_error')]
#[ORM\Index(name: 'idx_import_error_batch_line', columns: ['batch_id', 'line_number'])]
class ImportError
{
    public const VALUE_MAX = 200;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: ImportBatch::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private ImportBatch $batch,
        #[ORM\Column(type: Types::INTEGER)]
        private int $lineNumber,
        #[ORM\Column(length: 40, nullable: true)]
        private ?string $field,
        #[ORM\Column(length: 60)]
        private string $errorCode,
        #[ORM\Column(length: self::VALUE_MAX, nullable: true)]
        private ?string $value,
    ) {
        $this->id = Uuid::v7();
        if (null !== $this->value) {
            // Controles et bidi retires AVANT le stockage : ni l'ecran ni le rapport n'affichent une valeur falsifiee.
            $this->value = mb_substr(UntrustedText::clean($this->value), 0, self::VALUE_MAX);
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getBatch(): ImportBatch
    {
        return $this->batch;
    }

    public function getLineNumber(): int
    {
        return $this->lineNumber;
    }

    public function getField(): ?string
    {
        return $this->field;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }
}
