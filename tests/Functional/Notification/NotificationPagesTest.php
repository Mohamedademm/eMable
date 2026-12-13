<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Identity\Domain\User;
use App\Notification\Domain\Notification;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Compte > notifications (Lot 3.B) : chacun voit et modifie les siennes, rien d'autre ; CSRF ; pages privees ; motif echappe.
 */
final class NotificationPagesTest extends IdentityWebTestCase
{
    private const ALICE = 'alice-notif@example.test';
    private const BOB = 'bob-notif@example.test';

    private User $alice;
    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->createUser(self::ALICE);
        $this->bob = $this->createUser(self::BOB);
    }

    public function testAnonymousIsRedirectedToTheLogin(): void
    {
        $this->client->request('GET', '/fr/account/notifications');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $mine = $this->notify($this->alice, 'EM-2026-000001', 'Motif.');
        $this->client->request('POST', '/fr/account/notifications/'.$mine->getId()->toRfc4122().'/read');
        self::assertResponseRedirects();
        self::assertNull($this->readAt($mine), 'an anonymous POST changes nothing');
    }

    public function testEachUserSeesOnlyHisOwnNotificationsInAPrivatePage(): void
    {
        $this->notify($this->alice, 'EM-2026-000001', 'Motif pour alice seulement.');
        $this->notify($this->bob, 'EM-2026-000002', 'Motif pour bob seulement.');
        $this->login(self::ALICE);

        $this->client->request('GET', '/fr/account/notifications');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-reference="EM-2026-000001"', $html);
        self::assertStringContainsString('Motif pour alice seulement.', $html);
        self::assertStringNotContainsString('EM-2026-000002', $html);
        self::assertStringNotContainsString('Motif pour bob seulement.', $html);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', $html);
    }

    public function testStoredXssInTheReasonIsEscapedAndThePageHasNoInlineStyleOrScript(): void
    {
        $this->notify($this->alice, 'EM-2026-000001', '<script>alert(1)</script><img src=x onerror=alert(2)>');
        $this->login(self::ALICE);

        $crawler = $this->client->request('GET', '/fr/account/notifications');

        $list = $crawler->filter('#notifications-list')->html();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $list);
        self::assertStringNotContainsString('<script', $list);
        self::assertStringNotContainsString('<img', $list);
        // Le motif est du TEXTE (« onerror=... » y est inoffensif) : on controle les ATTRIBUTS reels des elements.
        foreach ($crawler->filter('#notifications-list, #notifications-list *') as $element) {
            foreach ($element->attributes ?? [] as $attribute) {
                self::assertDoesNotMatchRegularExpression('/^(style|on.+)$/i', $attribute->nodeName, 'no inline style or event handler');
                self::assertStringNotContainsStringIgnoringCase('javascript:', $attribute->nodeValue ?? '');
            }
        }
    }

    public function testMarkingReadNeedsTheRightCsrfTokenAndAffectsOnlyTheOwner(): void
    {
        $mine = $this->notify($this->alice, 'EM-2026-000001', 'Motif.');
        $theirs = $this->notify($this->bob, 'EM-2026-000002', 'Motif.');
        $crawler = $this->login(self::ALICE);
        $crawler = $this->client->request('GET', '/fr/account/notifications');
        $token = (string) $crawler->filter('#notification-'.$mine->getId()->toRfc4122().' input[name=_token]')->attr('value');
        self::assertNotSame('', $token);

        // Sans jeton / mauvais jeton : refuse, rien ne change.
        $this->client->request('POST', '/fr/account/notifications/'.$mine->getId()->toRfc4122().'/read');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/fr/account/notifications/'.$mine->getId()->toRfc4122().'/read', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->readAt($mine));

        // Le jeton de ma notification ne vaut pas pour celle d'un autre (jeton par notification) : 403 ; et un id d'autrui avec SON jeton est introuvable.
        $this->client->request('POST', '/fr/account/notifications/'.$theirs->getId()->toRfc4122().'/read', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $foreignToken = $this->csrfToken('notification_read_'.$theirs->getId()->toRfc4122());
        $this->client->request('POST', '/fr/account/notifications/'.$theirs->getId()->toRfc4122().'/read', ['_token' => $foreignToken]);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->readAt($theirs), 'IDOR: someone else notification is never marked read');

        // Inconnue : meme reponse que celle d'autrui.
        $unknown = Uuid::v7()->toRfc4122();
        $unknownToken = $this->csrfToken('notification_read_'.$unknown);
        $this->client->request('POST', '/fr/account/notifications/'.$unknown.'/read', ['_token' => $unknownToken]);
        self::assertResponseStatusCodeSame(404);

        // La sienne, avec le bon jeton : lue, retour vers la liste (destination fixe).
        $this->client->request('POST', '/fr/account/notifications/'.$mine->getId()->toRfc4122().'/read', ['_token' => $token, 'next' => 'https://evil.example/']);
        self::assertResponseRedirects('/fr/account/notifications');
        self::assertNotNull($this->readAt($mine));
        self::assertNull($this->readAt($theirs));
    }

    public function testReadAllMarksOnlyMyNotificationsAndIsPostOnly(): void
    {
        $mine = $this->notify($this->alice, 'EM-2026-000001', 'Motif.');
        $theirs = $this->notify($this->bob, 'EM-2026-000002', 'Motif.');
        $this->login(self::ALICE);
        $crawler = $this->client->request('GET', '/fr/account/notifications');

        $this->client->request('GET', '/fr/account/notifications/read-all');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/fr/account/notifications/read-all', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->readAt($mine));

        $this->client->submit($crawler->filter('#notifications-read-all')->form());
        self::assertResponseRedirects('/fr/account/notifications');
        self::assertNotNull($this->readAt($mine));
        self::assertNull($this->readAt($theirs));
    }

    public function testNothingIsChangedByAGetRequest(): void
    {
        $mine = $this->notify($this->alice, 'EM-2026-000001', 'Motif.');
        $this->login(self::ALICE);

        $this->client->request('GET', '/fr/account/notifications/'.$mine->getId()->toRfc4122().'/read');

        self::assertResponseStatusCodeSame(405);
        self::assertNull($this->readAt($mine));
    }

    public function testTheUnreadBadgeIsInTheAccountNavigationOfEveryAccountPageAndCountsOnlyMyUnread(): void
    {
        $this->login(self::ALICE);

        // Rien de non lu : le lien est la, sans compteur.
        $crawler = $this->client->request('GET', '/fr/account');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('nav.account-nav a#notification-badge[href="/fr/account/notifications"]'));
        self::assertCount(0, $crawler->filter('#notification-badge .notification-badge__count'));

        // Deux non lues pour alice, une pour bob : la pastille d'alice affiche 2 (jamais celles d'autrui).
        $this->notify($this->alice, 'EM-2026-000001', 'Motif.');
        $this->notify($this->alice, 'EM-2026-000002', 'Motif.');
        $this->notify($this->bob, 'EM-2026-000003', 'Motif.');
        foreach (['/fr/account', '/fr/my-listings', '/fr/account/notifications'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $count = $crawler->filter('nav.account-nav #notification-badge .notification-badge__count');
            self::assertCount(1, $count, $url);
            self::assertSame('2', trim($count->text()), $url);
            self::assertSame('2', $count->attr('data-unread'), $url);
        }
    }

    private function notify(User $user, string $reference, string $reason): Notification
    {
        $user = $this->em->getReference(User::class, $user->getId());
        \assert(null !== $user);
        $notification = new Notification($user, 'listing.rejected', 'listing', Uuid::v7()->toRfc4122(), ['reference' => $reference, 'reason' => $reason], new \DateTimeImmutable());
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
