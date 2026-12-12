<?php

declare(strict_types=1);

namespace App\Property\Media\Domain;

use App\Property\Domain\Listing;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Photo d'une annonce : metadonnees seulement, le fichier vit dans MediaStorage sous une cle ALEATOIRE
 * (jamais le nom envoye par l'utilisateur).
 *
 * Garanties rejouees en base (migration Lot 2.B) : une seule photo principale par annonce (index unique partiel),
 * 20 photos au plus (trigger), type/taille/dimensions/position bornes (CHECK).
 */
#[ORM\Entity(repositoryClass: ListingMediaRepository::class)]
#[ORM\Table(name: 'listing_media')]
#[ORM\UniqueConstraint(name: 'uniq_listing_media_file', columns: ['file_key'])]
#[ORM\UniqueConstraint(name: 'uniq_listing_media_primary', columns: ['listing_id'], options: ['where' => self::PRIMARY_PREDICATE])]
#[ORM\Index(name: 'idx_listing_media_order', columns: ['listing_id', 'position'])]
class ListingMedia
{
    /** Ecrit comme PostgreSQL le renvoie (pg_get_expr) pour que doctrine:schema:validate le juge identique. */
    public const PRIMARY_PREDICATE = 'is_primary';

    /** Forme de la cle de stockage : 2 hexa de repertoire + 32 hexa aleatoires. */
    public const FILE_KEY_PATTERN = '/\A[0-9a-f]{2}\/[0-9a-f]{32}\z/';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(name: 'is_primary')]
    private bool $primary = false;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $caption = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $thumbnailsReadyAt = null;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Listing::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Listing $listing,
        #[ORM\Column(length: 40)]
        private string $fileKey,
        #[ORM\Column(length: 20)]
        private string $mimeType,
        #[ORM\Column(type: Types::INTEGER)]
        private int $width,
        #[ORM\Column(type: Types::INTEGER)]
        private int $height,
        #[ORM\Column(type: Types::INTEGER)]
        private int $sizeBytes,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $position,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }

    public static function create(Listing $listing, string $fileKey, string $mimeType, int $width, int $height, int $sizeBytes, int $position, bool $primary, ?string $caption, \DateTimeImmutable $now): self
    {
        if (1 !== preg_match(self::FILE_KEY_PATTERN, $fileKey)) {
            throw new \InvalidArgumentException('Invalid media file key.');
        }
        if (!isset(MediaPolicy::ALLOWED_TYPES[$mimeType])) {
            throw MediaError::typeNotAllowed();
        }
        if ($position < 0 || $position >= MediaPolicy::MAX_PER_LISTING) {
            throw MediaError::limitReached();
        }

        $media = new self($listing, $fileKey, $mimeType, $width, $height, $sizeBytes, $position, $now);
        $media->primary = $primary;
        $media->caption = self::cleanCaption($caption);

        return $media;
    }

    /**
     * Texte brut (L2-i) : pas de caracteres de controle, pas de lien externe (§5.4), 200 caracteres au plus.
     * Vide => null.
     */
    public static function cleanCaption(?string $caption): ?string
    {
        if (null === $caption) {
            return null;
        }
        $caption = trim($caption, ' '); // seulement les espaces : trim() par defaut avalerait un octet nul final
        if ('' === $caption) {
            return null;
        }
        if (mb_strlen($caption) > MediaPolicy::CAPTION_MAX
            || !mb_check_encoding($caption, 'UTF-8')
            || 1 === preg_match('/[\x00-\x1F\x7F]/', $caption)
            || 1 === preg_match('~(?:https?://|ftp://|www\.|\b[a-z0-9-]+\.(?:com|net|org|info|biz|io|me|tn|fr|co)\b)~iu', $caption)) {
            throw MediaError::captionInvalid();
        }

        return $caption;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getListing(): Listing
    {
        return $this->listing;
    }

    public function getFileKey(): string
    {
        return $this->fileKey;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getExtension(): string
    {
        return MediaPolicy::ALLOWED_TYPES[$this->mimeType];
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getSizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    public function getCaption(): ?string
    {
        return $this->caption;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function areThumbnailsReady(): bool
    {
        return null !== $this->thumbnailsReadyAt;
    }

    public function getThumbnailsReadyAt(): ?\DateTimeImmutable
    {
        return $this->thumbnailsReadyAt;
    }

    /**
     * Cle de stockage d'une variante. La cle du fichier stocke ("large") n'a pas de suffixe.
     */
    public function storageKey(MediaVariant $variant): string
    {
        return match ($variant) {
            MediaVariant::Large => $this->fileKey.'.'.$this->getExtension(),
            default => $this->fileKey.'-'.$variant->value.'.'.$this->getExtension(),
        };
    }

    /**
     * @return list<string> toutes les cles de fichiers de cette photo (a supprimer avec la ligne)
     */
    public function allStorageKeys(): array
    {
        return array_map($this->storageKey(...), MediaVariant::cases());
    }

    public function moveTo(int $position): void
    {
        if ($position < 0 || $position >= MediaPolicy::MAX_PER_LISTING) {
            throw MediaError::orderInvalid();
        }
        $this->position = $position;
    }

    public function markPrimary(): void
    {
        $this->primary = true;
    }

    public function unmarkPrimary(): void
    {
        $this->primary = false;
    }

    public function changeCaption(?string $caption): void
    {
        $this->caption = self::cleanCaption($caption);
    }

    public function markThumbnailsReady(\DateTimeImmutable $now): void
    {
        $this->thumbnailsReadyAt = $now;
    }
}
