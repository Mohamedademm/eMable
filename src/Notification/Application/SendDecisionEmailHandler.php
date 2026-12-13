<?php

declare(strict_types=1);

namespace App\Notification\Application;

use App\Notification\Domain\Notification;
use App\Notification\Infrastructure\Mail\DecisionMailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Worker : envoie l'e-mail d'une notification (L3-d). Un echec d'envoi (SMTP indisponible...) laisse l'exception
 * remonter : Messenger relance (3 fois, delai croissant) puis range le message dans la file d'echecs.
 * La decision de moderation est deja validee et n'est jamais touchee ici.
 *
 * - idempotent : un e-mail deja parti (message en double, relance de la commande) n'est pas renvoye ;
 * - jamais d'e-mail a un compte ferme ou anonymise (l'adresse n'existe plus) : l'envoi est annule definitivement.
 * Envoi puis note de l'envoi : un echec entre les deux peut envoyer l'e-mail deux fois (au moins une fois, jamais zero).
 */
#[AsMessageHandler]
final class SendDecisionEmailHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DecisionMailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(SendDecisionEmail $message): void
    {
        $notification = $this->entityManager->find(Notification::class, $message->notificationId);
        if (!$notification instanceof Notification) {
            // Transaction de la decision annulee, ou notification purgee : rien a dire a personne, et rien a relancer.
            $this->logger->warning('Decision e-mail skipped: notification not found.', ['notification' => $message->notificationId]);

            return;
        }
        if (!$notification->isEmailPending()) {
            return; // deja envoye, ou annule
        }

        if ($notification->getUser()->isClosed()) {
            $notification->cancelEmail();
            $this->entityManager->flush();
            $this->logger->info('Decision e-mail cancelled: the recipient account is closed.', ['notification' => $message->notificationId]);

            return;
        }

        $this->mailer->send($notification);

        $notification->markEmailSent($this->clock->now());
        $this->entityManager->flush();
    }
}
