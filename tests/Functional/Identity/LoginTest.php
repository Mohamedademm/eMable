<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

/**
 * Connexion : message generique, limitation 5 essais / 15 min (6e tentative bloquee), CSRF, deconnexion.
 */
final class LoginTest extends IdentityWebTestCase
{
    public function testSixthAttemptIsBlockedEvenWithTheRightPassword(): void
    {
        $this->createUser('throttle@example.test');

        for ($i = 1; $i <= 5; ++$i) {
            $crawler = $this->login('throttle@example.test', 'wrong-password-'.$i);
            self::assertSame('/fr/login', $this->currentPath());
            self::assertSame($this->trans('Invalid credentials.', [], 'security'), trim($crawler->filter('#login-error')->text()));
        }

        // 6e tentative, BON mot de passe : refusee par la limitation.
        $crawler = $this->login('throttle@example.test');
        self::assertSame('/fr/login', $this->currentPath());
        $error = trim($crawler->filter('#login-error')->text());
        self::assertSame($this->trans('Too many failed login attempts, please try again in %minutes% minutes.', ['%minutes%' => 15], 'security'), $error);
        self::assertFalse($this->isLoggedIn());
    }

    public function testFourFailuresThenRightPasswordStillLogsIn(): void
    {
        $this->createUser('fourfail@example.test');
        for ($i = 1; $i <= 4; ++$i) {
            $this->login('fourfail@example.test', 'wrong-password-'.$i);
        }

        $crawler = $this->login('fourfail@example.test');
        self::assertSame('/fr/account', $this->currentPath());
        self::assertSame('fourfail@example.test', $crawler->filter('#account-email strong')->text());
    }

    public function testUnknownAccountAndWrongPasswordGiveTheSameMessage(): void
    {
        $this->createUser('known@example.test');

        $wrongPassword = trim($this->login('known@example.test', 'not-the-password')->filter('#login-error')->text());
        $unknownAccount = trim($this->login('unknown@example.test', 'not-the-password')->filter('#login-error')->text());

        self::assertSame($wrongPassword, $unknownAccount);
    }

    public function testCrossSiteLoginIsRefused(): void
    {
        $this->createUser('csrf.login@example.test');
        $this->client->request('POST', '/fr/login', [
            '_username' => 'csrf.login@example.test',
            '_password' => self::PASSWORD,
            '_csrf_token' => 'csrf-token',
        ], [], ['HTTP_ORIGIN' => 'https://attacker.example', 'HTTP_REFERER' => 'https://attacker.example/']);

        $crawler = $this->followAll();
        self::assertSame('/fr/login', $this->currentPath());
        self::assertSame($this->trans('Invalid CSRF token.', [], 'security'), trim($crawler->filter('#login-error')->text()));
        self::assertFalse($this->isLoggedIn());
    }

    public function testLogoutEndsTheSession(): void
    {
        $this->createUser('logout@example.test');
        $this->login('logout@example.test');
        self::assertTrue($this->isLoggedIn());

        $this->logout();

        $this->client->request('GET', '/fr/account');
        self::assertResponseRedirects('/fr/login');
    }

    public function testProtectedPagesRedirectAnonymousUsersToLogin(): void
    {
        foreach (['/fr/account', '/fr/account/security', '/fr/organizations', '/fr/organization/members', '/en/account'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects(str_starts_with($path, '/en') ? '/en/login' : '/fr/login', null, $path);
        }
    }
}
