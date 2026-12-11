<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

/**
 * Mot de passe oublie : reponse identique que le compte existe ou non, jeton a usage unique
 * (depot Doctrine reel : seule l'empreinte du jeton est stockee), nouveau mot de passe effectif, audit.
 */
final class ResetPasswordTest extends IdentityWebTestCase
{
    public function testResetWithoutEnumerationThenNewPasswordWorks(): void
    {
        $user = $this->createUser('forgot@example.test');
        $userId = $user->getId()->toRfc4122();

        $pages = [];
        $resetLink = null;
        foreach (['forgot@example.test' => 1, 'nobody@example.test' => 0] as $email => $expectedEmails) {
            $crawler = $this->client->request('GET', '/fr/reset-password');
            $this->submitForm($crawler, 'form[name="email_request_form"]', ['email_request_form[email]' => strtoupper($email)]);
            self::assertResponseRedirects('/fr/reset-password/check-email');
            self::assertQueuedEmailCount($expectedEmails);
            if (1 === $expectedEmails) {
                $emails = $this->queuedEmails();
                self::assertSame($email, self::recipient($emails[0]));
                $resetLink = $this->linkFrom($emails[0], 'reset-link');
            }
            $crawler = $this->followAll();
            self::assertSame($this->trans('identity.reset.check_email.body'), trim($crawler->filter('#reset-check-message')->text()));
            $pages[$email] = self::stableHtml((string) $this->client->getResponse()->getContent());
        }
        self::assertSame($pages['forgot@example.test'], $pages['nobody@example.test'], 'La page ne doit pas reveler si le compte existe.');

        // Seule l'empreinte du jeton est en base (le jeton public n'y figure pas).
        $publicToken = basename((string) parse_url($resetLink, \PHP_URL_PATH));
        $stored = $this->row('SELECT selector, hashed_token FROM reset_password_request WHERE user_id = :u', ['u' => $userId]);
        self::assertIsArray($stored);
        self::assertStringNotContainsString((string) $stored['hashed_token'], $publicToken);
        self::assertNotSame($publicToken, $stored['hashed_token']);
        self::assertSame(1, $this->auditCount('identity.user.password_reset_requested', $userId));

        // Lien : le jeton est retire de l'URL (session), puis formulaire.
        $this->client->request('GET', $resetLink);
        self::assertResponseRedirects('/fr/reset-password/reset');
        $crawler = $this->followAll();
        $this->submitForm($crawler, 'form[name="reset_password_form"]', [
            'reset_password_form[plainPassword][first]' => 'Brand-new-Pa55phrase-77',
            'reset_password_form[plainPassword][second]' => 'Brand-new-Pa55phrase-77',
        ]);
        self::assertResponseRedirects('/fr/login');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('identity.reset.success'), $this->flashText($crawler));
        self::assertSame(1, $this->auditCount('identity.user.password_reset', $userId));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM reset_password_request WHERE user_id = :u', ['u' => $userId]));

        // Jeton a usage unique.
        $this->client->request('GET', $resetLink);
        $crawler = $this->followAll();
        self::assertSame('/fr/reset-password', $this->currentPath());
        self::assertStringContainsString($this->trans('identity.reset.invalid'), $this->flashText($crawler));

        // Ancien mot de passe refuse, nouveau accepte.
        $this->login('forgot@example.test');
        self::assertSame('/fr/login', $this->currentPath());
        $crawler = $this->login('forgot@example.test', 'Brand-new-Pa55phrase-77');
        self::assertSame('/fr/account', $this->currentPath());
        self::assertSame('forgot@example.test', $crawler->filter('#account-email strong')->text());
    }

    public function testForgedResetTokenIsRejected(): void
    {
        $this->client->request('GET', '/fr/reset-password/reset/'.str_repeat('a', 40));
        $crawler = $this->followAll();

        self::assertSame('/fr/reset-password', $this->currentPath());
        self::assertStringContainsString($this->trans('identity.reset.invalid'), $this->flashText($crawler));
    }

    public function testResetPageWithoutTokenIs404(): void
    {
        $this->client->request('GET', '/fr/reset-password/reset');
        self::assertResponseStatusCodeSame(404);
    }
}
