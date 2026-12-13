<?php

declare(strict_types=1);

namespace App\Notification\Application;

use App\Identity\Domain\User;
use App\Notification\Domain\Notification;
use App\Property\Domain\Event\ListingDecided;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Ecouteur DANS la transaction de la decision (L3-d) : ecrit la notification in-app de chaque destinataire.
 * Persist sans flush : c'est le flush de la transaction de moderation qui l'enregistre, avec l'historique et l'audit
 * (ou rien du tout). Aucun appel externe ici : une exception defairait la decision.
 *
 * L'e-mail est marque "du" (email_requested) : sa mise en file et son envoi sont suivis ensuite (QueueDecisionEmail,
 * SendDecisionEmailHandler, commande de relance).
 */
#[AsEventListener(event: ListingDecided::class)]
final class RecordDecisionNotification
{
    public const TYPE_PREFIX = 'listing.';

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(ListingDecided $event): void
    {
        foreach ($event->recipientIds as $recipientId) {
            $recipient = $this->entityManager->find(User::class, $recipientId);
            if (!$recipient instanceof User || $recipient->isClosed()) {
                continue; // compte ferme ou anonymise : personne a notifier
            }

            $this->entityManager->persist(new Notification(
                $recipient,
                self::TYPE_PREFIX.$event->decision->value,
                'listing',
                $event->listingId,
                ['reference' => $event->reference, 'reason' => $event->reason],
                $event->occurredAt,
                $event->notificationId($recipientId),
                emailRequested: true,
            ));
        }
    }
}
