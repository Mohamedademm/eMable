<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Identity\Domain\User;
use App\Notification\Domain\Notification;
use App\Tests\Functional\Admin\Support\TestLabels;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Notifications du compte : boutons repetes distinguables par un lecteur d'ecran, message de statut apres « Marquer comme
 * lue », motif saisi par un moderateur rendu avec dir="auto" (texte arabe ou latin dans une page de l'autre sens).
 */
final class NotificationFeedbackTest extends IdentityWebTestCase
{
    use TestLabels;

    private const ALICE = 'alice-feedback@example.test';

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->createUser(self::ALICE);
    }

    public function testEachMarkAsReadButtonNamesItsNotification(): void
    {
        $this->addTestLabels(['notification.mark_read_named' => 'READ-LABEL {reference}']);
        $this->notify('EM-2026-000101', 'Premier motif.');
        $this->notify('EM-2026-000102', 'Second motif.');
        $this->login(self::ALICE);

        $crawler = $this->client->request('GET', '/fr/account/notifications');

        $labels = $crawler->filter('#notifications-list form[action$="/read"] button')->each(static fn ($b): string => (string) $b->attr('aria-label'));
        sort($labels);
        self::assertSame(['READ-LABEL EM-2026-000101', 'READ-LABEL EM-2026-000102'], $labels, 'un nom accessible distinct par bouton');
    }

    public function testMarkingAsReadAnnouncesTheResultAndTheReasonIsDirAuto(): void
    {
        $this->addTestLabels(['notification.flash.read' => 'STATUS-READ']);
        $mine = $this->notify('EM-2026-000103', "سبب الرفض\nSecond line");
        $this->login(self::ALICE);
        $crawler = $this->client->request('GET', '/fr/account/notifications');
        self::assertSame('auto', $crawler->filter('blockquote.notification-reason')->attr('dir'));

        $this->client->submit($crawler->filter('#notification-'.$mine->getId()->toRfc4122().' form')->form());
        self::assertResponseRedirects('/fr/account/notifications');
        $page = $this->client->followRedirect();

        // Message de statut annonce (role="status"), pas seulement un changement visuel.
        $status = $page->filter('.alert--success[role="status"]');
        self::assertCount(1, $status);
        self::assertStringContainsString('STATUS-READ', $status->text());
    }

    private function notify(string $reference, string $reason): Notification
    {
        $user = $this->em->getReference(User::class, $this->alice->getId());
        \assert(null !== $user);
        $notification = new Notification($user, 'listing.rejected', 'listing', Uuid::v7()->toRfc4122(), ['reference' => $reference, 'reason' => $reason], new \DateTimeImmutable());
        $this->em->persist($notification);
        $this->em->flush();

        return $notification;
    }
}
