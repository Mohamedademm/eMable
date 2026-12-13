<?php

declare(strict_types=1);

namespace App\Notification\Application;

use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use App\Property\Domain\Event\ListingDecided;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Ecouteur APRES validation de la decision (L3-d) : met l'e-mail de chaque destinataire en file (Messenger "async")
 * et le note (email_queued_at).
 *
 * Aucune exception ne sort d'ici : si la file est indisponible, la decision (deja validee) et la notification in-app
 * restent, l'erreur est journalisee (sans adresse ni motif) et l'e-mail reste "jamais mis en file" : la commande
 * app:notifications:requeue-emails le reprendra. L'envoi lui-meme (et ses relances) se passe dans le worker.
 */
#[AsEventListener(event: ListingDecided::COMMITTED)]
final class QueueDecisionEmail
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly NotificationRepository $notifications,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(ListingDecided $event): void
    {
        foreach ($event->recipientIds as $recipientId) {
            $id = $event->notificationId($recipientId);
            try {
                $this->bus->dispatch(new SendDecisionEmail($id->toRfc4122()));
                $this->notifications->markEmailQueued($id, $this->clock->now());
            } catch (\Throwable $e) {
                $this->logger->error('Decision e-mail could not be queued; the decision is kept.', [
                    'listing' => $event->listingId,
                    'decision' => $event->decision->value,
                    'exception' => $e::class,
                ]);
            }
        }
    }
}
