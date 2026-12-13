<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use App\Notification\Application\EmailRequeuer;
use App\Notification\Application\SendDecisionEmailHandler;
use App\Notification\Domain\Notification;
use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use App\Tests\Integration\Moderation\ModerationDatabaseTestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Suivi persistant de l'e-mail d'une notification (Lot 3.B / F1) : du / mis en file / envoye, relance d'un e-mail perdu
 * par app:notifications:requeue-emails, jamais d'e-mail a un compte ferme. Aucun e-mail reel : Mailer de test + file en memoire.
 */
final class NotificationDeliveryTest extends ModerationDatabaseTestCase
{
    public function testTheEmailLifecycleIsTrackedFromQueuedToSentAndNeverSentTwice(): void
    {
        $notification = $this->publishedNotificationOfAlice();

        $row = $this->emailRow($notification);
        self::assertTrue($row['requested']);
        self::assertNotNull($row['queued'], 'the queueing is recorded');
        self::assertNull($row['sent']);

        $message = $this->queuedDecisionEmails()[0];
        $handler = $this->service(SendDecisionEmailHandler::class);
        $handler($message);
        $handler($message); // message en double : rien de plus ne part

        self::assertNotNull($this->emailRow($notification)['sent'], 'the delivery is recorded');
        self::assertCount(1, self::getMailerMessages());
    }

    public function testALostEmailIsRequeuedByTheCommandAndNotBeforeItIsDue(): void
    {
        // La file est en panne au moment de la decision : decision et notification gardees, e-mail jamais mis en file.
        $listing = $this->inModerationListing($this->alice);
        $this->moderationOn($this->em, $this->productionListeners($this->downBus()))->publish($listing, $this->moderator, $listing->getVersion());
        $notification = $this->notificationsOf($this->alice)[0];
        $row = $this->emailRow($notification);
        self::assertTrue($row['requested']);
        self::assertNull($row['queued']);
        self::assertNull($row['sent']);
        self::assertSame([], $this->queuedDecisionEmails());

        $command = $this->command();

        // Trop recent (delai par defaut) : le worker est peut-etre simplement en cours, on n'y touche pas.
        $command->execute([]);
        self::assertSame(Command::SUCCESS, $command->getStatusCode());
        self::assertStringContainsString('0 e-mail(s) due', $command->getDisplay());
        self::assertSame([], $this->queuedDecisionEmails());

        // Simulation : compte, ne remet rien en file.
        $command->execute(['--older-than' => '0', '--dry-run' => true]);
        self::assertStringContainsString('1 e-mail(s) due, 0 requeued (dry run)', $command->getDisplay());
        self::assertSame([], $this->queuedDecisionEmails());

        // Relance reelle : un message Messenger pour cette notification, note dans email_queued_at.
        $command->execute(['--older-than' => '0']);
        self::assertSame(Command::SUCCESS, $command->getStatusCode());
        self::assertStringContainsString('1 e-mail(s) due, 1 requeued', $command->getDisplay());
        $queued = $this->queuedDecisionEmails();
        self::assertCount(1, $queued);
        self::assertSame($notification->getId()->toRfc4122(), $queued[0]->notificationId);
        self::assertNotNull($this->emailRow($notification)['queued']);

        // Le worker l'envoie : plus rien n'est du, une nouvelle relance ne remet rien en file.
        $this->service(SendDecisionEmailHandler::class)($queued[0]);
        self::assertNotNull($this->emailRow($notification)['sent']);
        $command->execute(['--older-than' => '0']);
        self::assertStringContainsString('0 e-mail(s) due', $command->getDisplay());
        self::assertCount(1, $this->queuedDecisionEmails());
        self::assertCount(1, self::getMailerMessages());
    }

    public function testTheCommandRejectsInvalidOptions(): void
    {
        $command = $this->command();

        self::assertSame(Command::INVALID, $command->execute(['--older-than' => '-3']));
        self::assertSame(Command::INVALID, $command->execute(['--limit' => '0']));
    }

    public function testRequeueKeepsTheEmailDueWhileTheQueueIsStillDown(): void
    {
        $listing = $this->inModerationListing($this->alice);
        $this->moderationOn($this->em, $this->productionListeners($this->downBus()))->publish($listing, $this->moderator, $listing->getVersion());
        $notification = $this->notificationsOf($this->alice)[0];

        $requeuer = new EmailRequeuer($this->service(NotificationRepository::class), $this->downBus(), $this->service(ClockInterface::class), new NullLogger());

        self::assertSame(['found' => 1, 'queued' => 0], $requeuer->requeue(0));
        self::assertNull($this->emailRow($notification)['queued'], 'still due for the next run');
    }

    public function testNoEmailIsSentToAClosedAccountAndItLeavesTheRequeueList(): void
    {
        $notification = $this->publishedNotificationOfAlice();
        $message = $this->queuedDecisionEmails()[0];

        // Le proprietaire ferme son compte (anonymisation) entre la decision et l'envoi.
        $this->alice->closeAndAnonymize($this->now);
        $this->em->flush();

        $this->service(SendDecisionEmailHandler::class)($message);

        self::assertSame([], self::getMailerMessages(), 'nothing is sent to an anonymised address');
        $row = $this->emailRow($notification);
        self::assertFalse($row['requested'], 'the e-mail is cancelled for good');
        self::assertNull($row['sent']);
        $command = $this->command();
        $command->execute(['--older-than' => '0']);
        self::assertStringContainsString('0 e-mail(s) due', $command->getDisplay());
    }

    // --- Utilitaires --------------------------------------------------------------------

    private function publishedNotificationOfAlice(): Notification
    {
        $listing = $this->inModerationListing($this->alice);
        $this->moderation()->publish($listing, $this->moderator, $listing->getVersion());
        $notifications = $this->notificationsOf($this->alice);
        self::assertCount(1, $notifications);

        return $notifications[0];
    }

    private function downBus(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('queue down');
            }
        };
    }

    private function command(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find('app:notifications:requeue-emails'));
    }

    /**
     * Etat PERSISTE de l'e-mail (lu en base, pas dans le gestionnaire : les mises a jour de suivi sont des requetes directes).
     *
     * @return array{requested: bool, queued: ?string, sent: ?string}
     */
    private function emailRow(Notification $notification): array
    {
        $row = $this->connection->fetchAssociative('SELECT email_requested, email_queued_at, email_sent_at FROM notification WHERE id = ?', [$notification->getId()->toRfc4122()]);
        self::assertIsArray($row);

        return [
            'requested' => (bool) $row['email_requested'],
            'queued' => null === $row['email_queued_at'] ? null : (string) $row['email_queued_at'],
            'sent' => null === $row['email_sent_at'] ? null : (string) $row['email_sent_at'],
        ];
    }
}
