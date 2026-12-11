<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

/**
 * Parcours complet inscription -> e-mail -> clic du lien -> CHOIX du mot de passe -> connexion,
 * sans enumeration de comptes. Le mot de passe n'est jamais demande a l'inscription.
 */
final class RegistrationFlowTest extends IdentityWebTestCase
{
    public function testRegistrationEmailLinkPasswordChoiceThenLogin(): void
    {
        $crawler = $this->client->request('GET', '/fr/register');
        self::assertResponseIsSuccessful();
        // Aucun champ mot de passe a l'inscription.
        self::assertCount(0, $crawler->filter('input[type="password"]'));
        self::assertCount(1, $crawler->filter('input[name="registration_form[email]"]'));
        $this->submitForm($crawler, 'form[name="registration_form"]', [
            'registration_form[email]' => '  New.User@Example.TEST ',
        ]);

        self::assertResponseRedirects('/fr/register/check-email');
        // Un e-mail avec lien signe, en file (Messenger), a l'adresse normalisee.
        self::assertQueuedEmailCount(1);
        $emails = $this->queuedEmails();
        self::assertCount(1, $emails);
        self::assertSame('new.user@example.test', self::recipient($emails[0]));
        self::assertSame($this->trans('email.verify_email.subject'), $emails[0]->getSubject());
        self::assertStringContainsString($this->trans('email.verify_email.cta'), (string) $emails[0]->getHtmlBody());
        $link = $this->linkFrom($emails[0], 'verify-link');
        self::assertStringContainsString('/fr/verify/email?', $link);
        self::assertStringContainsString('signature=', $link);

        $user = $this->row('SELECT id, verified_at, password FROM app_user WHERE email = :e', ['e' => 'new.user@example.test']);
        self::assertIsArray($user);
        self::assertNull($user['verified_at']);
        self::assertNotSame('', (string) $user['password']);
        self::assertSame(1, $this->auditCount('identity.user.registered', (string) $user['id']));

        $crawler = $this->followAll();
        self::assertSame($this->trans('identity.check_email.body'), trim($crawler->filter('#check-email-message')->text()));

        // Avant le choix du mot de passe : connexion refusee.
        $this->login('new.user@example.test');
        self::assertSame('/fr/login', $this->currentPath());
        self::assertFalse($this->isLoggedIn());

        // Clic du lien : page "Choisissez votre mot de passe" ; le compte reste NON verifie.
        $crawler = $this->openSetPasswordPage($link);
        self::assertSame($this->trans('identity.set_password.title'), trim($crawler->filter('h1')->text()));
        self::assertSame($user['password'], $this->accountState('new.user@example.test')['password']);
        self::assertNull($this->accountState('new.user@example.test')['verified_at']);
        self::assertSame(0, $this->auditCount('identity.user.email_verified', (string) $user['id']));

        // Choix du mot de passe : compte verifie, redirection vers la connexion avec un message de succes.
        $this->submitSetPassword($crawler, self::PASSWORD);
        self::assertResponseRedirects('/fr/login');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('identity.verify.success'), $this->flashText($crawler));
        $state = $this->accountState('new.user@example.test');
        self::assertNotNull($state['verified_at']);
        self::assertNotSame($user['password'], $state['password']);
        self::assertSame(1, $this->auditCount('identity.user.email_verified', (string) $user['id']));
        self::assertSame(1, $this->auditCount('identity.user.password_set', (string) $user['id']));

        $crawler = $this->login('new.user@example.test');
        self::assertSame('/fr/account', $this->currentPath());
        self::assertSame('new.user@example.test', $crawler->filter('#account-email strong')->text());
    }

    public function testClickingTheLinkAloneNeverVerifiesTheAccount(): void
    {
        $link = $this->register('lazy@example.test');
        self::assertNotNull($link);
        $before = $this->accountState('lazy@example.test');

        $this->openSetPasswordPage($link);
        // Meme apres plusieurs clics (GET), rien ne change : il faut un formulaire valide.
        $this->openSetPasswordPage($link);

        self::assertSame($before, $this->accountState('lazy@example.test'));
        self::assertSame(0, $this->auditCount('identity.user.email_verified'));
        self::assertSame(0, $this->auditCount('identity.user.password_set'));
    }

    public function testTamperedVerificationLinkIsRejectedOnGetAndPostWithNoStateChange(): void
    {
        $link = $this->register('tamper@example.test');
        self::assertNotNull($link);
        $before = $this->accountState('tamper@example.test');

        // Page legitime, pour disposer d'un corps de formulaire valide (jeton CSRF compris) : ce sont bien
        // la signature, et non le CSRF, qui refusent les requetes ci-dessous.
        $crawler = $this->openSetPasswordPage($link);
        $body = $crawler->filter('form[name="set_password_form"]')->form([
            'set_password_form[plainPassword][first]' => self::PASSWORD,
            'set_password_form[plainPassword][second]' => self::PASSWORD,
        ])->getPhpValues();

        $forgeries = [
            'signature falsifiee' => (string) preg_replace('/signature=[^&]+/', 'signature=forged', $link),
            'expiration repoussee' => (string) preg_replace('/expires=\d+/', 'expires=9999999999', $link),
            'autre compte' => (string) preg_replace('/([?&])id=[^&]+/', '$1id=00000000-0000-7000-8000-000000000000', $link),
            'sans signature' => (string) preg_replace('/&?signature=[^&]+/', '', $link),
        ];
        foreach ($forgeries as $label => $forged) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, $forged, 'POST' === $method ? $body : []);
                self::assertResponseRedirects('/fr/verify/resend', null, \sprintf('%s %s', $method, $label));
                $crawler = $this->followAll();
                self::assertStringContainsString($this->trans('identity.verify.invalid'), $this->flashText($crawler), \sprintf('%s %s', $method, $label));
                self::assertSame($before, $this->accountState('tamper@example.test'), \sprintf('%s %s', $method, $label));
            }
        }
        self::assertSame(0, $this->auditCount('identity.user.email_verified'));
    }

    public function testRegistrationResponseIsIdenticalWhetherEmailExistsOrNot(): void
    {
        $this->createUser('taken@example.test');
        $this->createUser('pending@example.test', verified: false);

        $pages = [];
        $subjects = [
            'taken@example.test' => 'email.account_exists.subject',
            'pending@example.test' => 'email.verify_email.subject',
            'free@example.test' => 'email.verify_email.subject',
        ];
        foreach ($subjects as $email => $expectedSubject) {
            $crawler = $this->client->request('GET', '/fr/register');
            $this->submitForm($crawler, 'form[name="registration_form"]', [
                'registration_form[email]' => $email,
            ]);
            self::assertResponseRedirects('/fr/register/check-email');
            // Un e-mail dans les trois cas : rien a observer cote page.
            $emails = $this->queuedEmails();
            self::assertCount(1, $emails);
            self::assertSame($email, self::recipient($emails[0]));
            self::assertSame($this->trans($expectedSubject), $emails[0]->getSubject());

            $this->followAll();
            $pages[$email] = self::stableHtml((string) $this->client->getResponse()->getContent());
        }

        self::assertSame($pages['taken@example.test'], $pages['free@example.test']);
        self::assertSame($pages['pending@example.test'], $pages['free@example.test']);
        // Un seul compte par adresse.
        foreach (array_keys($subjects) as $email) {
            self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM app_user WHERE email = :e', ['e' => $email]));
        }
    }

    /**
     * Jeton CSRF sans etat (convention du projet, csrf.yaml) : la protection repose sur l'origine ;
     * une requete venant d'une AUTRE origine est refusee, meme avec une valeur de jeton.
     */
    public function testCrossSiteRegistrationIsRefusedAndCreatesNothing(): void
    {
        $this->client->request('POST', '/fr/register', ['registration_form' => [
            'email' => 'nocsrf@example.test',
            '_token' => 'csrf-token',
        ]], [], ['HTTP_ORIGIN' => 'https://attacker.example', 'HTTP_REFERER' => 'https://attacker.example/form']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('form.csrf_invalid'), (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM app_user WHERE email = :e', ['e' => 'nocsrf@example.test']));
        self::assertQueuedEmailCount(0);
    }

    public function testCrossSitePasswordChoiceIsRefusedAndChangesNothing(): void
    {
        $link = $this->register('xsite@example.test');
        self::assertNotNull($link);
        $before = $this->accountState('xsite@example.test');

        $this->client->request('POST', $link, ['set_password_form' => [
            'plainPassword' => ['first' => self::PASSWORD, 'second' => self::PASSWORD],
            '_token' => 'csrf-token',
        ]], [], ['HTTP_ORIGIN' => 'https://attacker.example', 'HTTP_REFERER' => 'https://attacker.example/form']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('form.csrf_invalid'), (string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->accountState('xsite@example.test'));
    }

    public function testWeakPasswordIsRefusedWithFieldErrorAndAccountStaysUnverified(): void
    {
        $link = $this->register('weak@example.test');
        self::assertNotNull($link);
        $before = $this->accountState('weak@example.test');

        // Trop court.
        $crawler = $this->openSetPasswordPage($link);
        $this->submitSetPassword($crawler, 'short');
        self::assertResponseStatusCodeSame(422);
        $error = $this->client->getCrawler()->filter('#set_password_form_plainPassword_first_error');
        self::assertCount(1, $error);
        self::assertStringContainsString($this->trans('identity.password.too_short'), $error->text());
        self::assertSame($before, $this->accountState('weak@example.test'));

        // Assez long mais trop facile a deviner.
        $this->submitSetPassword($this->client->getCrawler(), 'aaaaaaaaaaaaaaaa');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('identity.password.too_weak'), $this->client->getCrawler()->filter('#set_password_form_plainPassword_first_error')->text());
        self::assertSame($before, $this->accountState('weak@example.test'));

        // Deux saisies differentes.
        $this->submitSetPassword($this->client->getCrawler(), self::PASSWORD, self::PASSWORD.'-autre');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('identity.password.mismatch'), (string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->accountState('weak@example.test'));
        self::assertSame(0, $this->auditCount('identity.user.email_verified'));
        self::assertFalse($this->isLoggedIn());
    }
}
