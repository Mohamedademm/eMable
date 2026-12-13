<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use App\Notification\Application\NotificationCenter;
use App\Notification\Application\SendDecisionEmail;
use App\Notification\Application\SendDecisionEmailHandler;
use App\Notification\Domain\Notification;
use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use App\Notification\Infrastructure\Mail\DecisionMailer;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Tests\Integration\Moderation\ModerationDatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Notifications (Lot 3.B, L3-d) : une decision = historique + audit + UNE notification in-app + UN message Messenger ;
 * un echec d'envoi ne defait jamais la decision ; chacun ne voit que SES notifications.
 */
final class NotificationTest extends ModerationDatabaseTestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function decisions(): iterable
    {
        yield 'publish' => ['publish', 'in_moderation', 'published', 'listing.published'];
        yield 'reject' => ['reject', 'in_moderation', 'rejected', 'listing.rejected'];
        yield 'correction' => ['request_correction', 'in_moderation', 'needs_correction', 'listing.correction_requested'];
        yield 'suspend' => ['suspend', 'published', 'suspended', 'listing.suspended'];
    }

    #[DataProvider('decisions')]
    public function testDecisionCreatesOneInAppNotificationAndOneQueuedEmail(string $transition, string $from, string $to, string $type): void
    {
        $listing = $this->listingIn(ListingStatus::from($from), $this->alice);
        $reason = 'Motif de la decision de test.';

        $this->decide($transition, $listing, $reason);

        self::assertSame($to, $this->dbStatus($listing));
        self::assertSame(1, $this->countHistory($listing, $transition));
        self::assertSame(1, $this->countAudit('property.listing.'.$transition, $listing));

        $notifications = $this->notificationsOf($this->alice);
        self::assertCount(1, $notifications, 'exactly one in-app notification for the owner');
        self::assertSame($type, $notifications[0]->getType());
        self::assertSame($listing->getId()->toRfc4122(), $notifications[0]->getObjectId());
        self::assertSame($listing->getReference(), $notifications[0]->getPayload()['reference']);
        self::assertNull($notifications[0]->getReadAt());
        self::assertSame('publish' === $transition ? null : $reason, $notifications[0]->getPayload()['reason']);
        self::assertSame([], $this->notificationsOf($this->moderator), 'the moderator is not notified');

        $queued = $this->queuedDecisionEmails();
        self::assertCount(1, $queued, 'exactly one queued e-mail message');
        self::assertSame($notifications[0]->getId()->toRfc4122(), $queued[0]->notificationId);
        self::assertSame(['notificationId'], array_keys(get_object_vars($queued[0])), 'no address, no reason in the queue');
    }

    public function testTakeOverAndOwnerTransitionsNotifyNobody(): void
    {
        $listing = $this->submittedListing($this->alice);
        $this->moderation()->takeOver($listing, $this->moderator, $listing->getVersion());

        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertSame([], $this->queuedDecisionEmails());
    }

    public function testARefusedDecisionCreatesNothing(): void
    {
        $listing = $this->inModerationListing($this->alice);
        try {
            $this->moderation()->reject($listing, $this->moderator, 'court', $listing->getVersion());
        } catch (\Throwable) {
        }

        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertSame([], $this->queuedDecisionEmails());
    }

    public function testAMailFailureNeverRollsBackTheDecision(): void
    {
        // (a) La file Messenger est en panne au moment de la decision : decision et notification sont gardees.
        $failingBus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('queue down');
            }
        };
        $listing = $this->inModerationListing($this->alice);
        $this->moderationOn($this->em, $this->productionListeners($failingBus))->publish($listing, $this->moderator, $listing->getVersion());

        self::assertSame('published', $this->dbStatus($listing));
        self::assertSame(1, $this->countAudit('property.listing.publish', $listing));
        self::assertCount(1, $this->notificationsOf($this->alice));

        // (b) Le SMTP est en panne dans le worker : l'exception remonte (Messenger relancera), la decision n'est pas touchee.
        $listing2 = $this->inModerationListing($this->bob);
        $this->moderation()->reject($listing2, $this->moderator, 'Photos non conformes.', $listing2->getVersion());
        $message = $this->queuedDecisionEmails()[0];

        $failingMailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new TransportException('smtp down');
            }
        };
        $handler = new SendDecisionEmailHandler(
            $this->em,
            new DecisionMailer($failingMailer, self::getContainer()->get(TranslatorInterface::class), self::getContainer()->get(UrlGeneratorInterface::class)),
            new NullLogger(),
            self::getContainer()->get(ClockInterface::class),
        );
        try {
            $handler($message);
            self::fail('A transport failure must reach Messenger (retry, then failure transport).');
        } catch (TransportException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame('rejected', $this->dbStatus($listing2));
        self::assertSame(1, $this->countAudit('property.listing.reject', $listing2));
        self::assertCount(1, $this->notificationsOf($this->bob));
    }

    public function testAnUnknownNotificationIsSkippedWithoutError(): void
    {
        $handler = $this->service(SendDecisionEmailHandler::class);
        $handler(new SendDecisionEmail(Uuid::v7()->toRfc4122()));

        self::assertQueuedEmailCount(0);
    }

    public function testNotificationsOfAnotherUserAreInvisible(): void
    {
        $mine = $this->notify($this->alice, 'Pour alice');
        $hers = $this->notify($this->bob, 'Pour bob');
        $center = $this->service(NotificationCenter::class);
        $repository = $this->service(NotificationRepository::class);

        $page = $center->page($this->alice);
        self::assertSame([$mine->getId()->toRfc4122()], array_map(static fn (Notification $n): string => $n->getId()->toRfc4122(), $page['items']));
        self::assertSame(1, $page['total']);
        self::assertSame(1, $center->unreadCount($this->alice));
        self::assertNull($repository->findOneOfUser($hers->getId(), $this->alice));

        // IDOR : alice ne peut ni lire ni marquer lue la notification de bob (meme identifiant valide).
        self::assertFalse($center->markRead($this->alice, $hers->getId()));
        self::assertSame(0, $repository->markReadForUser($hers->getId(), $this->alice, $this->now));
        self::assertNull($this->readAt($hers));

        // "Tout marquer lu" ne touche que les siennes.
        self::assertSame(1, $center->markAllRead($this->alice));
        self::assertNotNull($this->readAt($mine));
        self::assertNull($this->readAt($hers));
        self::assertSame(0, $center->unreadCount($this->alice));
        self::assertSame(1, $center->unreadCount($this->bob));

        // Marquer lue la sienne : une fois, idempotent.
        self::assertTrue($center->markRead($this->bob, $hers->getId()));
        self::assertNotNull($this->readAt($hers));
        self::assertTrue($center->markRead($this->bob, $hers->getId()));
    }

    public function testNotificationsAreListedNewestFirstAndPaginated(): void
    {
        $center = $this->service(NotificationCenter::class);
        for ($i = 1; $i <= 5; ++$i) {
            $this->notify($this->alice, 'Motif '.$i, new \DateTimeImmutable(\sprintf('2026-12-0%d 10:00:00', $i)));
        }

        $first = $center->page($this->alice, 1, 2);
        self::assertSame(5, $first['total']);
        self::assertSame(3, $first['pages']);
        self::assertSame(['Motif 5', 'Motif 4'], array_map(static fn (Notification $n): ?string => $n->getPayload()['reason'], $first['items']));
        self::assertSame(['Motif 1'], array_map(static fn (Notification $n): ?string => $n->getPayload()['reason'], $center->page($this->alice, 99, 2)['items']));
    }

    // --- Utilitaires --------------------------------------------------------------------

    private function decide(string $transition, Listing $listing, string $reason): void
    {
        $moderation = $this->moderation();
        match ($transition) {
            'publish' => $moderation->publish($listing, $this->moderator, $listing->getVersion()),
            'reject' => $moderation->reject($listing, $this->moderator, $reason, $listing->getVersion()),
            'request_correction' => $moderation->requestCorrection($listing, $this->moderator, $reason, $listing->getVersion()),
            'suspend' => $moderation->suspend($listing, $this->moderator, $reason, $listing->getVersion()),
            default => throw new \LogicException('Unknown transition '.$transition),
        };
    }

    private function notify(\App\Identity\Domain\User $user, string $reason, ?\DateTimeImmutable $at = null): Notification
    {
        $notification = new Notification($user, 'listing.rejected', 'listing', Uuid::v7()->toRfc4122(), ['reference' => 'EM-2026-000001', 'reason' => $reason], $at ?? $this->now);
        $this->em->persist($notification);
        $this->em->flush();

        return $notification;
    }

    private function readAt(Notification $notification): ?string
    {
        $value = $this->connection->fetchOne('SELECT read_at FROM notification WHERE id = ?', [$notification->getId()->toRfc4122()]);

        return null === $value || false === $value ? null : (string) $value;
    }
}
