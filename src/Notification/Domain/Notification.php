<?php

declare(strict_types=1);

namespace App\Notification\Domain;

use App\Identity\Domain\User;
use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Notification in-app minimale (L3-d) : une ligne par evenement destine a UN utilisateur, lue ou non.
 *
 * Pas de temps reel : la pastille et la liste sont lues a l'affichage du compte. Le contenu est une donnee
 * structuree (type + reference de l'objet + parametres), jamais du HTML : le texte vient des traductions
 * et les parametres (motif compris) sont echappes par Twig.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Table(name: 'notification')]
#[ORM\Index(name: 'idx_notification_user_unread', columns: ['user_id', 'read_at', 'created_at'])]
#[ORM\Index(name: 'idx_notification_email_pending', columns: ['email_requested', 'email_sent_at', 'email_queued_at'])]
class Notification
{
    public const MAX_PAYLOAD_TEXT = 2_000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    /** L'e-mail de cette notification doit-il partir (decision de moderation : oui ; notification in-app seule : non) ? */
    #[ORM\Column(options: ['default' => false])]
    private bool $emailRequested;

    /** Derniere mise en file Messenger de l'e-mail (null : jamais mis en file, p. ex. file indisponible a ce moment). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailQueuedAt = null;

    /** Envoi accepte par le transport e-mail (null : pas encore, ou annule). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailSentAt = null;

    /**
     * @param array<string, string|null> $payload parametres d'affichage (reference, motif...) : texte brut uniquement
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        /** Ex. "listing.published" : sert de cle de traduction (notification.<type>.*) et de gabarit d'e-mail. */
        #[ORM\Column(length: 50)]
        private string $type,
        #[ORM\Column(length: 30)]
        private string $objectType,
        #[ORM\Column(length: 36)]
        private string $objectId,
        #[ORM\Column(type: Types::JSON)]
        private array $payload,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        ?Uuid $id = null,
        bool $emailRequested = false,
    ) {
        $this->id = $id ?? Uuid::v7();
        $this->emailRequested = $emailRequested;
        $this->payload = array_map(
            static fn (?string $value): ?string => null === $value ? null : mb_substr($value, 0, self::MAX_PAYLOAD_TEXT),
            $payload,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getObjectType(): string
    {
        return $this->objectType;
    }

    public function getObjectId(): string
    {
        return $this->objectId;
    }

    /**
     * @return array<string, string|null>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function isRead(): bool
    {
        return null !== $this->readAt;
    }

    public function isEmailRequested(): bool
    {
        return $this->emailRequested;
    }

    public function getEmailQueuedAt(): ?\DateTimeImmutable
    {
        return $this->emailQueuedAt;
    }

    public function getEmailSentAt(): ?\DateTimeImmutable
    {
        return $this->emailSentAt;
    }

    /** Vrai tant que l'e-mail est du et n'est pas parti : la commande de relance le reprend. */
    public function isEmailPending(): bool
    {
        return $this->emailRequested && null === $this->emailSentAt;
    }

    public function markEmailSent(\DateTimeImmutable $now): void
    {
        $this->emailSentAt ??= $now;
    }

    /** Plus d'e-mail a envoyer (destinataire dont le compte est ferme) : sortie definitive de la file de relance. */
    public function cancelEmail(): void
    {
        $this->emailRequested = false;
    }

    public function markRead(\DateTimeImmutable $now): void
    {
        $this->readAt ??= $now;
    }
}
