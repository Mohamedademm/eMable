<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use App\Notification\Application\SendDecisionEmailHandler;
use App\Property\Domain\ListingStatus;
use App\Tests\Integration\Moderation\ModerationDatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

/**
 * Rendu de l'e-mail de decision (Lot 3.B) : langue de l'utilisateur, motif echappe, objet sans donnee sensible.
 * Aucun e-mail reel : le Mailer de test journalise le message, le transport reste en memoire.
 */
final class MailRenderingTest extends ModerationDatabaseTestCase
{
    public function testReasonIsEscapedInTheEmailBody(): void
    {
        $reason = '<script>alert(1)</script> <img src=x onerror=alert(2)> "quote" & ligne';
        $listing = $this->inModerationListing($this->alice);
        $this->moderation()->reject($listing, $this->moderator, $reason."\nDeuxieme ligne.", $listing->getVersion());

        $email = $this->deliver();
        $html = (string) $email->getHtmlBody();

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        self::assertStringContainsString('&quot;quote&quot; &amp; ligne', $html);
        self::assertStringContainsString("<br />\nDeuxieme ligne.", $html, 'line breaks are rendered after escaping');
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<script>', (string) $email->getTextBody());
    }

    public function testSubjectAndEnvelopeCarryNoReasonNoTitleAndOnlyTheOwner(): void
    {
        $listing = $this->inModerationListing($this->alice);
        $this->moderation()->reject($listing, $this->moderator, 'Motif confidentiel tres precis.', $listing->getVersion());

        $email = $this->deliver();

        self::assertStringNotContainsString('confidentiel', $email->getSubject() ?? '');
        self::assertStringNotContainsString($listing->getTitle(), $email->getSubject() ?? '');
        self::assertStringNotContainsString($listing->getReference(), $email->getSubject() ?? '');
        self::assertCount(1, $email->getTo());
        self::assertSame('alice@example.test', $email->getTo()[0]->getAddress());
        self::assertSame([], $email->getCc());
        self::assertSame([], $email->getBcc());
        self::assertSame('no-reply@emable.example', $email->getFrom()[0]->getAddress());
        self::assertStringContainsString($listing->getReference(), (string) $email->getHtmlBody());
        self::assertStringContainsString('Motif confidentiel tres precis.', (string) $email->getHtmlBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'french' => ['fr', 'ltr'];
        yield 'arabic' => ['ar', 'rtl'];
        yield 'english' => ['en', 'ltr'];
    }

    #[DataProvider('locales')]
    public function testTheEmailIsInTheUsersLanguage(string $locale, string $direction): void
    {
        $this->alice->changeLocale($locale);
        $this->em->flush();
        $listing = $this->inModerationListing($this->alice);
        $this->moderation()->publish($listing, $this->moderator, $listing->getVersion());

        $html = (string) $this->deliver()->getHtmlBody();

        self::assertStringContainsString(\sprintf('<html lang="%s" dir="%s">', $locale, $direction), $html);
        // Le lien pointe vers "Mes annonces" dans la langue de l'utilisateur (URL absolue produite par le routeur).
        self::assertMatchesRegularExpression(\sprintf('~href="https?://[^"/]+/%s/my-listings"~', $locale), $html);
    }

    public function testEveryDecisionHasItsOwnSubjectKey(): void
    {
        $subjects = [];
        foreach ([ListingStatus::InModeration, ListingStatus::InModeration] as $i => $status) {
            $listing = $this->listingIn($status, $this->alice);
            0 === $i ? $this->moderation()->publish($listing, $this->moderator, $listing->getVersion()) : $this->moderation()->reject($listing, $this->moderator, 'Motif de test.', $listing->getVersion());
        }
        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof \App\Notification\Application\SendDecisionEmail) {
                $this->service(SendDecisionEmailHandler::class)($message);
            }
        }
        foreach (self::getMailerMessages() as $message) {
            \assert($message instanceof Email);
            $subjects[] = $message->getSubject();
        }

        self::assertCount(2, $subjects);
        self::assertCount(2, array_unique($subjects), 'published and rejected e-mails are told apart by their subject');
    }

    /**
     * Execute le message en file comme le worker et rend le message envoye au Mailer.
     */
    private function deliver(): Email
    {
        $queued = $this->queuedDecisionEmails();
        self::assertCount(1, $queued);
        $this->service(SendDecisionEmailHandler::class)($queued[0]);

        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage(0);
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }
}
