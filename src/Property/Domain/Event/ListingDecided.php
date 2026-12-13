<?php

declare(strict_types=1);

namespace App\Property\Domain\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Evenement de domaine "une annonce a fait l'objet d'une decision de moderation" (L3-d).
 *
 * Emis par ListingModerationService en DEUX temps, avec le MEME objet :
 *  - sous le nom de la classe, DANS la transaction de la decision (apres historique + audit, avant la validation) :
 *    les ecouteurs ecrivent dans la meme transaction (notification in-app) ; une exception ici defait la decision, donc
 *    ces ecouteurs ne font que des ecritures en base ;
 *  - sous le nom COMMITTED, APRES la validation : les ecouteurs de cet instant (mise en file de l'e-mail) ne peuvent
 *    plus defaire la decision.
 *
 * Destinataires : le proprietaire nominal du bien s'il y a encore acces ; sinon (ancien membre d'agence, compte ferme)
 * les membres de l'agence qui peuvent modifier l'annonce. Liste calculee par le service de moderation, jamais ici.
 *
 * N'embarque que des identifiants et le motif (jamais une entite, jamais d'adresse e-mail) : serialisable, sans effet de bord.
 */
final readonly class ListingDecided
{
    public const COMMITTED = 'property.listing_decided.committed';

    /** Espace de noms UUID v5 de l'identifiant de notification (constante arbitraire, publique : ce n'est pas un secret). */
    private const EVENT_NAMESPACE = '6f1b6a1e-3c0e-5b0b-9a43-7a1f4d2c8e10';

    /**
     * @param list<string> $recipientIds identifiants des destinataires (peut etre vide : personne a prevenir)
     */
    public function __construct(
        public string $listingId,
        public string $reference,
        public ListingDecision $decision,
        public array $recipientIds,
        public string $moderatorId,
        public ?string $reason,
        public \DateTimeImmutable $occurredAt,
    ) {
    }

    /**
     * Identifiant STABLE de la notification d'un destinataire (UUID v5 de annonce + decision + instant + destinataire) :
     * les deux ecouteurs (dans la transaction, apres validation) designent ainsi la meme notification sans partager d'etat,
     * et un evenement rejoue ne cree pas de doublon.
     */
    public function notificationId(string $recipientId): Uuid
    {
        return Uuid::v5(Uuid::fromString(self::EVENT_NAMESPACE), \sprintf('%s|%s|%s|%s', $this->listingId, $this->decision->value, $this->occurredAt->format('U.u'), $recipientId));
    }
}
