<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Annonce : porte l'operation (vente/location), le prix, le statut et l'historique d'un bien (L2-a).
 *
 * Garanties du domaine (rejouees par des CHECK / index en base, migration Lot 2) :
 * - cycle de vie : SEULES les transitions de ListingTransition passent par apply() ; l'etat n'a pas de setter ;
 * - prix coherent (Price) + historise a chaque changement ;
 * - une seule annonce ACTIVE par (bien, operation) : index unique partiel uniq_listing_active_per_operation ;
 * - vendue seulement en vente, louee seulement en location.
 *
 * L'autorisation (QUI peut declencher quoi) n'est PAS ici : ListingVoter + ListingTransitionService.
 */
#[ORM\Entity(repositoryClass: ListingRepository::class)]
#[ORM\Table(name: 'listing')]
#[ORM\UniqueConstraint(name: 'uniq_listing_reference', columns: ['reference'])]
#[ORM\Index(name: 'idx_listing_property', columns: ['property_id'])]
#[ORM\Index(name: 'idx_listing_status', columns: ['status'])]
#[ORM\Index(name: 'idx_listing_fingerprint', columns: ['duplicate_fingerprint'])]
// Une seule annonce ACTIVE par (bien, operation) : etats ListingStatus::activeSlot().
#[ORM\UniqueConstraint(name: 'uniq_listing_active_per_operation', columns: ['property_id', 'operation'], options: ['where' => self::ACTIVE_SLOT_PREDICATE])]
// Index partiels "annonces publiees" : recherche (operation, prix) et tache d'expiration.
#[ORM\Index(name: 'idx_listing_published_price', columns: ['operation', 'price_amount'], options: ['where' => self::PUBLISHED_PREDICATE])]
#[ORM\Index(name: 'idx_listing_published_expiry', columns: ['expires_at'], options: ['where' => self::PUBLISHED_PREDICATE])]
class Listing
{
    /** Duree de publication par defaut (jours), a confirmer par le commanditaire. */
    public const DEFAULT_PUBLICATION_DAYS = 90;

    /**
     * Predicats des index partiels, ecrits comme PostgreSQL les renvoie (pg_get_expr) pour que
     * doctrine:schema:validate les juge identiques. A garder alignes avec ListingStatus::activeSlot().
     */
    public const PUBLISHED_PREDICATE = "((status)::text = 'published'::text)";
    public const ACTIVE_SLOT_PREDICATE = "((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('submitted'::character varying)::text, ('in_moderation'::character varying)::text, ('needs_correction'::character varying)::text, ('published'::character varying)::text, ('reserved'::character varying)::text, ('suspended'::character varying)::text]))";

    public const TITLE_MAX = 160;
    public const DESCRIPTION_MAX = 10_000;
    public const REASON_MAX = 2_000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20, enumType: ListingStatus::class)]
    private ListingStatus $status = ListingStatus::Draft;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $description = '';

    #[ORM\Column(length: 20, enumType: PriceMode::class)]
    private PriceMode $priceMode;

    /** Montant dans la plus petite unite de la devise (millimes pour le TND, D11). */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $priceAmount = null;

    #[ORM\Column(length: 3, nullable: true)]
    private ?string $priceCurrency = null;

    #[ORM\Column(length: 10, nullable: true, enumType: RentPeriod::class)]
    private ?RentPeriod $rentPeriod = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $contactName = null;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $contactPhone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $contactEmail = null;

    /** Motif de la derniere decision defavorable (correction, rejet, suspension), montre a l'auteur. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $moderationReason = null;

    /** Empreinte de detection de doublons (L2-h), recalculee a chaque soumission. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $duplicateFingerprint = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    /** Debut de publication. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    /** Fin de publication : au-dela, l'annonce n'est plus "disponible" meme si la tache d'expiration n'a pas encore tourne. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Verrou optimiste : deux transitions concurrentes ne peuvent pas toutes les deux reussir. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    /** @var Collection<int, PriceHistory> */
    #[ORM\OneToMany(targetEntity: PriceHistory::class, mappedBy: 'listing', cascade: ['persist'], fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['changedAt' => 'ASC'])]
    private Collection $priceHistory;

    /** @var Collection<int, ListingStatusHistory> */
    #[ORM\OneToMany(targetEntity: ListingStatusHistory::class, mappedBy: 'listing', cascade: ['persist'], fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['occurredAt' => 'ASC'])]
    private Collection $statusHistory;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Property::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Property $property,
        #[ORM\Column(length: 10, enumType: Operation::class)]
        private Operation $operation,
        #[ORM\Column(length: 20)]
        private string $reference,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->updatedAt = $createdAt;
        $this->priceHistory = new ArrayCollection();
        $this->statusHistory = new ArrayCollection();
    }

    /**
     * Cree un brouillon (non visible publiquement) avec son premier prix et sa premiere ligne d'historique.
     */
    public static function draft(
        Property $property,
        Operation $operation,
        string $reference,
        string $title,
        string $description,
        Price $price,
        ?User $actor,
        \DateTimeImmutable $now,
    ): self {
        $listing = new self($property, $operation, $reference, $now);
        $listing->title = self::cleanText($title, 'title', self::TITLE_MAX);
        $listing->description = self::cleanText($description, 'description', self::DESCRIPTION_MAX, multiline: true);
        $listing->setPrice($price);
        $listing->priceHistory->add(new PriceHistory($listing, $price, $actor, $now));
        $listing->statusHistory->add(new ListingStatusHistory($listing, null, ListingStatus::Draft, null, $actor, null, $now));
        $listing->refreshFingerprint();

        return $listing;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getProperty(): Property
    {
        return $this->property;
    }

    public function getOperation(): Operation
    {
        return $this->operation;
    }

    public function getStatus(): ListingStatus
    {
        return $this->status;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getPrice(): Price
    {
        return Price::fromParts($this->priceMode, $this->priceAmount, $this->priceCurrency, $this->rentPeriod);
    }

    public function getContactName(): ?string
    {
        return $this->contactName;
    }

    public function getContactPhone(): ?string
    {
        return $this->contactPhone;
    }

    public function getContactEmail(): ?string
    {
        return $this->contactEmail;
    }

    public function getModerationReason(): ?string
    {
        return $this->moderationReason;
    }

    public function getDuplicateFingerprint(): ?string
    {
        return $this->duplicateFingerprint;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * @return list<PriceHistory>
     */
    public function getPriceHistory(): array
    {
        return array_values($this->priceHistory->toArray());
    }

    /**
     * @return list<ListingStatusHistory>
     */
    public function getStatusHistory(): array
    {
        return array_values($this->statusHistory->toArray());
    }

    /**
     * Retournee par les recherches de biens disponibles : statut "publiee" ET fin de publication non atteinte
     * (meme requete que ListingRepository::availableQueryBuilder).
     */
    public function isAvailableAt(\DateTimeImmutable $now): bool
    {
        return $this->status->isAvailable() && (null === $this->expiresAt || $this->expiresAt > $now);
    }

    public function isPubliclyVisible(): bool
    {
        return $this->status->isPubliclyVisible();
    }

    /**
     * Visible du public A CET INSTANT : publiee ou reservee ET non expiree (expires_at passe = retiree, meme si la tache
     * d'expiration n'a pas encore tourne). Meme regle que le predicat SQL des pages publiques (PublicListingPredicate::VISIBLE).
     */
    public function isPubliclyVisibleAt(\DateTimeImmutable $now): bool
    {
        return $this->status->isPubliclyVisible() && (null === $this->expiresAt || $this->expiresAt > $now);
    }

    public function canApply(ListingTransition $transition): bool
    {
        if (!\in_array($this->status, $transition->sources(), true)) {
            return false;
        }

        return match ($transition) {
            ListingTransition::MarkSold => Operation::Sale === $this->operation,
            ListingTransition::MarkRented => Operation::Rent === $this->operation,
            default => true,
        };
    }

    /**
     * @return list<ListingTransition> transitions possibles depuis l'etat courant (hors autorisation)
     */
    public function availableTransitions(): array
    {
        return array_values(array_filter(ListingTransition::cases(), $this->canApply(...)));
    }

    /**
     * Applique une transition du cycle de vie (cahier §5.1) ou leve PropertyError. Retourne la ligne
     * d'historique creee (deja rattachee a l'annonce) : l'appelant ecrit l'audit dans la meme transaction.
     */
    public function apply(ListingTransition $transition, ?User $actor, ?string $reason, \DateTimeImmutable $now): ListingStatusHistory
    {
        if (!\in_array($this->status, $transition->sources(), true)) {
            throw PropertyError::transitionForbidden($this->status->value, $transition->value);
        }
        if (ListingTransition::MarkSold === $transition && Operation::Sale !== $this->operation
            || ListingTransition::MarkRented === $transition && Operation::Rent !== $this->operation) {
            throw PropertyError::operationMismatch($transition->value, $this->operation->value);
        }

        $reason = null === $reason ? null : trim($reason);
        if ('' === $reason) {
            $reason = null;
        }
        if ($transition->requiresReason() && null === $reason) {
            throw PropertyError::reasonRequired($transition->value);
        }
        if (null !== $reason) {
            $reason = self::cleanText($reason, 'reason', self::REASON_MAX, multiline: true);
        }

        $from = $this->status;
        $this->status = $transition->target();
        $this->updatedAt = $now;

        switch ($transition) {
            case ListingTransition::Submit:
            case ListingTransition::Resubmit:
                $this->submittedAt = $now;
                break;
            case ListingTransition::Renew:
                $this->submittedAt = $now;
                $this->publishedAt = null;
                $this->expiresAt = null;
                break;
            case ListingTransition::Publish:
                $this->publishedAt = $now;
                $this->expiresAt = $now->modify('+'.self::DEFAULT_PUBLICATION_DAYS.' days');
                $this->moderationReason = null;
                break;
            case ListingTransition::Reactivate:
                if (null === $this->expiresAt || $this->expiresAt <= $now) {
                    $this->expiresAt = $now->modify('+'.self::DEFAULT_PUBLICATION_DAYS.' days');
                }
                $this->moderationReason = null;
                break;
            case ListingTransition::RequestCorrection:
            case ListingTransition::Reject:
            case ListingTransition::Suspend:
                $this->moderationReason = $reason;
                break;
            case ListingTransition::Restore:
                $this->submittedAt = null;
                $this->publishedAt = null;
                $this->expiresAt = null;
                break;
            default:
                break;
        }

        $history = new ListingStatusHistory($this, $from, $this->status, $transition, $actor, $reason, $now);
        $this->statusHistory->add($history);

        return $history;
    }

    /**
     * Titre et description (texte brut, L2-i) : uniquement en brouillon ou apres demande de correction.
     */
    public function editContent(string $title, string $description, \DateTimeImmutable $now): void
    {
        $this->assertContentEditable();
        $this->title = self::cleanText($title, 'title', self::TITLE_MAX);
        $this->description = self::cleanText($description, 'description', self::DESCRIPTION_MAX, multiline: true);
        $this->updatedAt = $now;
    }

    public function changeContact(?string $name, ?string $phone, ?string $email, \DateTimeImmutable $now): void
    {
        $this->assertContentEditable();

        $name = null === $name ? null : trim($name);
        $phone = null === $phone ? null : trim($phone);
        $email = null === $email ? null : mb_strtolower(trim($email));

        if (null !== $name && ('' !== $name && mb_strlen($name) > 120 || 1 === preg_match('/[\x00-\x1F\x7F]/', $name))) {
            throw PropertyError::invalidText('contactName');
        }
        if (null !== $phone && '' !== $phone && 1 !== preg_match('/^\+?[0-9][0-9 ().-]{5,28}$/D', $phone)) {
            throw PropertyError::invalidText('contactPhone');
        }
        if (null !== $email && '' !== $email && (mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL))) {
            throw PropertyError::invalidText('contactEmail');
        }

        $this->contactName = '' === $name ? null : $name;
        $this->contactPhone = '' === $phone ? null : $phone;
        $this->contactEmail = '' === $email ? null : $email;
        $this->updatedAt = $now;
    }

    /**
     * Change le prix (et l'operation reste inchangee). Ajoute une ligne PriceHistory a CHAQUE changement
     * effectif ; renvoie null si le prix est identique (aucune ligne inutile).
     */
    public function changePrice(Price $price, ?User $actor, \DateTimeImmutable $now): ?PriceHistory
    {
        if (!$this->status->isPriceEditable()) {
            throw PropertyError::priceLocked($this->status->value);
        }
        if ($price->equals($this->getPrice())) {
            return null;
        }

        $this->setPrice($price);
        $this->updatedAt = $now;
        $entry = new PriceHistory($this, $price, $actor, $now);
        $this->priceHistory->add($entry);
        $this->refreshFingerprint();

        return $entry;
    }

    /**
     * A appeler quand le bien ou le prix a change (au moins a chaque soumission).
     */
    public function refreshFingerprint(): void
    {
        $this->duplicateFingerprint = ListingFingerprint::compute($this->property, $this->operation, $this->getPrice());
    }

    private function setPrice(Price $price): void
    {
        $price->assertCompatibleWith($this->operation);
        $this->priceMode = $price->mode;
        $this->priceAmount = $price->amount();
        $this->priceCurrency = $price->currency();
        $this->rentPeriod = $price->period;
    }

    private function assertContentEditable(): void
    {
        if (!$this->status->isContentEditable()) {
            throw PropertyError::contentLocked($this->status->value);
        }
    }

    private static function cleanText(string $text, string $field, int $max, bool $multiline = false): string
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        $forbidden = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (mb_strlen($text) > $max || 1 === preg_match($forbidden, $text) || !mb_check_encoding($text, 'UTF-8')) {
            throw PropertyError::invalidText($field);
        }

        return $text;
    }
}
