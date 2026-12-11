<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Verdict Lot 1, corrections obligatoires 1 et 2 : injection d'en-tete Host dans les liens d'e-mail
 * et pre-detournement de compte a l'inscription (mot de passe choisi APRES preuve de controle de l'adresse).
 */
final class AccountTakeoverProtectionTest extends IdentityWebTestCase
{
    private const ATTACKER_PASSWORD = 'Attacker-Pa55phrase-q7Lm';
    private const VICTIM_PASSWORD = 'Victim-Own-Pa55phrase-w3Rt';

    public function testForgedHostHeaderIsRefusedAndNoResetLinkPointsToIt(): void
    {
        $this->createUser('victim@example.test');

        // Hote hors liste blanche (framework.trusted_hosts) : requete refusee, meme pour une page publique.
        $this->client->request('GET', 'http://evil.test/fr/login');
        self::assertResponseStatusCodeSame(400);

        // Le scenario d'attaque du verdict : POST du reset avec Host et Origin forges, compte existant.
        $this->client->request('POST', 'http://evil.test/fr/reset-password', [
            'email_request_form' => ['email' => 'victim@example.test'],
        ], [], ['HTTP_ORIGIN' => 'http://evil.test']);
        self::assertResponseStatusCodeSame(400);
        self::assertQueuedEmailCount(0);
    }

    public function testResetEmailLinkUsesTheTrustedHost(): void
    {
        $this->createUser('victim@example.test');

        $crawler = $this->client->request('GET', '/fr/reset-password');
        self::assertResponseIsSuccessful();
        $this->submitForm($crawler, 'form[name="email_request_form"]', [
            'email_request_form[email]' => 'victim@example.test',
        ]);

        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        $link = $this->linkFrom($emails[0], 'reset-link');
        self::assertStringStartsWith('http://localhost/fr/reset-password/reset/', $link);
        self::assertStringNotContainsString('evil.test', (string) $emails[0]->getHtmlBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linkChoices(): iterable
    {
        yield 'la victime clique le dernier lien' => ['last'];
        yield 'la victime clique le premier lien' => ['first'];
    }

    /**
     * Scenario R1 du contre-verdict : la victime s'inscrit, puis l'attaquant inscrit la meme adresse
     * (sans pouvoir fixer de mot de passe). Les deux liens arrivent dans la boite de la VICTIME.
     */
    #[DataProvider('linkChoices')]
    public function testVictimRegistersFirstAttackerSecondVictimStillOwnsTheAccount(string $which): void
    {
        $first = $this->register('victim@example.test');
        $hashAfterVictim = $this->accountState('victim@example.test')['password'];
        $second = $this->register('victim@example.test');
        self::assertNotNull($first);
        self::assertNotNull($second);

        $this->assertVictimOwnsTheAccountAfterClicking('first' === $which ? $first : $second, 'first' === $which ? $second : $first, $hashAfterVictim);
    }

    /**
     * Ordre inverse : l'attaquant s'inscrit d'abord (son lien part dans la boite de la victime),
     * la victime s'inscrit ensuite.
     */
    #[DataProvider('linkChoices')]
    public function testAttackerRegistersFirstVictimSecondVictimStillOwnsTheAccount(string $which): void
    {
        $first = $this->register('victim@example.test');
        $hashAfterAttacker = $this->accountState('victim@example.test')['password'];
        $second = $this->register('victim@example.test');
        self::assertNotNull($first);
        self::assertNotNull($second);

        $this->assertVictimOwnsTheAccountAfterClicking('first' === $which ? $first : $second, 'first' === $which ? $second : $first, $hashAfterAttacker);
    }

    public function testUnverifiedAccountRefusesEveryPasswordWithoutRevealingItsState(): void
    {
        self::assertNotNull($this->register('pending@example.test'));

        $this->login('ghost@example.test', self::PASSWORD);
        $ghostError = $this->client->getCrawler()->filter('#login-error')->text();
        $notVerified = $this->trans('auth.email_not_verified', [], 'security');
        self::assertStringNotContainsString($notVerified, $ghostError);

        foreach (['', self::PASSWORD, self::ATTACKER_PASSWORD, 'pending@example.test'] as $candidate) {
            $this->login('pending@example.test', $candidate);
            self::assertSame('/fr/login', $this->currentPath(), \sprintf('Mot de passe essaye : "%s"', $candidate));
            $error = $this->client->getCrawler()->filter('#login-error')->text();
            // Jamais "adresse non verifiee" (ce qui prouverait que le mot de passe est juste) : meme message qu'un compte inconnu.
            self::assertStringNotContainsString($notVerified, $error, \sprintf('Mot de passe essaye : "%s"', $candidate));
            if ('' !== $candidate) {
                self::assertSame($ghostError, $error);
            }
            self::assertFalse($this->isLoggedIn());
        }
        self::assertFalse($this->passwordMatches('pending@example.test', ''));
    }

    public function testSignedLinkCannotBeReplayedAfterThePasswordWasChosen(): void
    {
        $link = $this->register('replay@example.test');
        self::assertNotNull($link);
        $crawler = $this->openSetPasswordPage($link);
        $replayBody = $crawler->filter('form[name="set_password_form"]')->form([
            'set_password_form[plainPassword][first]' => self::ATTACKER_PASSWORD,
            'set_password_form[plainPassword][second]' => self::ATTACKER_PASSWORD,
        ])->getPhpValues();
        $this->submitSetPassword($crawler, self::VICTIM_PASSWORD);
        self::assertResponseRedirects('/fr/login');
        $after = $this->accountState('replay@example.test');
        self::assertNotNull($after['verified_at']);

        // Rejeu du lien (GET) : message neutre, aucun formulaire.
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/fr/verify/resend');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('identity.verify.invalid'), $this->flashText($crawler));
        self::assertCount(0, $crawler->filter('form[name="set_password_form"]'));

        // Rejeu avec un corps valide (jeton CSRF compris) et un autre mot de passe : refuse, rien ne change.
        $this->client->request('POST', $link, $replayBody);
        self::assertResponseRedirects('/fr/verify/resend');
        self::assertSame($after, $this->accountState('replay@example.test'));
        self::assertSame(1, $this->auditCount('identity.user.password_set'));
        self::assertSame(1, $this->auditCount('identity.user.email_verified'));

        $this->login('replay@example.test', self::ATTACKER_PASSWORD);
        self::assertFalse($this->isLoggedIn());
        $this->login('replay@example.test', self::VICTIM_PASSWORD);
        self::assertTrue($this->isLoggedIn());
    }

    public function testRegisteringAgainDoesNotChangeAVerifiedAccount(): void
    {
        $this->createUser('owner@example.test');
        $before = $this->accountState('owner@example.test');

        self::assertNull($this->register('owner@example.test'));
        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        self::assertSame($this->trans('email.account_exists.subject'), $emails[0]->getSubject());

        self::assertSame($before, $this->accountState('owner@example.test'));
        $this->login('owner@example.test');
        self::assertTrue($this->isLoggedIn());
    }

    public function testRegisteringAgainOnAnUnverifiedAccountResendsALinkWithoutTouchingThePassword(): void
    {
        $this->createUser('pending@example.test', verified: false);
        $before = $this->accountState('pending@example.test');

        self::assertNotNull($this->register('pending@example.test'));

        self::assertSame($before, $this->accountState('pending@example.test'));
        self::assertSame(0, $this->auditCount('identity.user.registration_restarted'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM app_user WHERE email = :e', ['e' => 'pending@example.test']));
    }

    public function testLinkResendsAreLimitedPerAddressAndIp(): void
    {
        // 1 creation + 3 renvois acceptes (limiteur verification_email_resend : 3 / 15 min), puis plus d'e-mail.
        for ($i = 1; $i <= 4; ++$i) {
            self::assertNotNull($this->register('flood@example.test'), \sprintf('Envoi %d', $i));
        }
        self::assertNull($this->register('flood@example.test'));
    }

    private function assertVictimOwnsTheAccountAfterClicking(string $clicked, string $other, string $hashBeforeSecondRegistration): void
    {
        // La deuxieme inscription n'a pas touche au mot de passe (inutilisable) : l'empreinte est inchangee.
        self::assertSame($hashBeforeSecondRegistration, $this->accountState('victim@example.test')['password']);

        $crawler = $this->openSetPasswordPage($clicked);
        $this->submitSetPassword($crawler, self::VICTIM_PASSWORD);
        self::assertResponseRedirects('/fr/login');

        // Le mot de passe de l'attaquant n'existe pas ; celui de la victime, oui.
        self::assertFalse($this->passwordMatches('victim@example.test', self::ATTACKER_PASSWORD));
        $this->login('victim@example.test', self::ATTACKER_PASSWORD);
        self::assertFalse($this->isLoggedIn());
        $this->login('victim@example.test', self::VICTIM_PASSWORD);
        self::assertTrue($this->isLoggedIn());
        $this->logout();

        // L'autre lien est mort : le compte est deja verifie, personne ne peut plus choisir de mot de passe.
        $this->client->request('GET', $other);
        self::assertResponseRedirects('/fr/verify/resend');
        self::assertSame(1, $this->auditCount('identity.user.password_set'));
    }

    private function passwordMatches(string $email, string $plain): bool
    {
        $user = new User($email, new \DateTimeImmutable());
        $user->setPassword($this->accountState($email)['password']);

        return static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $plain);
    }
}
