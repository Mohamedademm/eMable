<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\OrganizationRole;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Compte : profil (langue, notifications), mot de passe, changement d'e-mail avec re-verification
 * de la NOUVELLE adresse, fermeture (anonymisation + invalidation des sessions + audit).
 */
final class AccountTest extends IdentityWebTestCase
{
    private const NEW_PASSWORD = 'Other-test-Pa55phrase-Zq81';

    public function testProfileUpdateChangesLocaleAndNotificationsAndIsAudited(): void
    {
        $user = $this->createUser('profile@example.test');
        $crawler = $this->login('profile@example.test');

        $this->submitForm($crawler, '#profile-form', [
            'profile_form[displayName]' => 'Samia Test',
            'profile_form[locale]' => 'en',
            'profile_form[emailNotifications]' => false,
        ]);
        self::assertResponseRedirects('/en/account');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('account.profile.saved', [], 'messages', 'en'), $this->flashText($crawler));
        self::assertSame('en', $crawler->filter('#profile_form_locale option[selected]')->attr('value'));

        $row = $this->row('SELECT locale, display_name, email_notifications FROM app_user WHERE id = :id', ['id' => $user->getId()->toRfc4122()]);
        self::assertIsArray($row);
        self::assertSame(['locale' => 'en', 'display_name' => 'Samia Test', 'email_notifications' => false], $row);
        self::assertSame(1, $this->auditCount('identity.user.profile_updated', $user->getId()->toRfc4122()));
    }

    public function testPasswordChangeRequiresTheCurrentPasswordAndIsAudited(): void
    {
        $user = $this->createUser('pwd.change@example.test');
        $crawler = $this->login('pwd.change@example.test');

        // Mot de passe actuel faux : refuse, erreur sur le champ, rien ne change.
        $this->submitForm($crawler, '#password-form', [
            'change_password_form[currentPassword]' => 'not-my-password',
            'change_password_form[plainPassword][first]' => self::NEW_PASSWORD,
            'change_password_form[plainPassword][second]' => self::NEW_PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(
            $this->trans('account.password.current_invalid'),
            $this->client->getCrawler()->filter('#change_password_form_currentPassword_error')->text(),
        );
        self::assertSame(0, $this->auditCount('identity.user.password_changed'));

        $this->submitForm($this->client->getCrawler(), '#password-form', [
            'change_password_form[currentPassword]' => self::PASSWORD,
            'change_password_form[plainPassword][first]' => self::NEW_PASSWORD,
            'change_password_form[plainPassword][second]' => self::NEW_PASSWORD,
        ]);
        self::assertResponseRedirects('/fr/account');
        self::assertStringContainsString($this->trans('account.password.changed'), $this->flashText($this->followAll()));
        self::assertSame(1, $this->auditCount('identity.user.password_changed', $user->getId()->toRfc4122()));

        $this->logout();
        $this->login('pwd.change@example.test');
        self::assertSame('/fr/login', $this->currentPath(), 'Ancien mot de passe refuse.');
        $this->login('pwd.change@example.test', self::NEW_PASSWORD);
        self::assertSame('/fr/account', $this->currentPath());
    }

    public function testEmailChangeIsAppliedOnlyAfterVerifyingTheNewAddress(): void
    {
        $user = $this->createUser('old.address@example.test');
        $userId = $user->getId()->toRfc4122();
        $crawler = $this->login('old.address@example.test');

        $this->submitForm($crawler, '#email-form', [
            'change_email_form[newEmail]' => 'New.Address@Example.test',
            'change_email_form[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/fr/account');

        // Lien de verification a la NOUVELLE adresse, alerte a l'ancienne.
        $emails = $this->queuedEmails();
        self::assertCount(2, $emails);
        $byRecipient = [];
        foreach ($emails as $email) {
            $byRecipient[self::recipient($email)] = $email;
        }
        self::assertSame($this->trans('email.email_change_verify.subject'), $byRecipient['new.address@example.test']->getSubject());
        self::assertSame($this->trans('email.email_change_notice.subject'), $byRecipient['old.address@example.test']->getSubject());
        $link = $this->linkFrom($byRecipient['new.address@example.test'], 'verify-link');
        self::assertStringContainsString('/fr/account/email/verify?', $link);

        // Rien n'est applique avant la verification.
        $crawler = $this->followAll();
        self::assertSame('new.address@example.test', $crawler->filter('#account-pending-email strong')->text());
        $row = $this->row('SELECT email, pending_email FROM app_user WHERE id = :id', ['id' => $userId]);
        self::assertSame(['email' => 'old.address@example.test', 'pending_email' => 'new.address@example.test'], $row);

        // Lien falsifie : refuse.
        $this->client->request('GET', (string) preg_replace('/signature=[^&]+/', 'signature=forged', $link));
        self::assertResponseRedirects('/fr/account');
        self::assertSame('old.address@example.test', $this->row('SELECT email FROM app_user WHERE id = :id', ['id' => $userId])['email'] ?? null);

        // Lien valide : adresse changee, session fermee, reconnexion avec la nouvelle adresse.
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/fr/login');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('account.email.changed'), $this->flashText($crawler));
        $row = $this->row('SELECT email, pending_email FROM app_user WHERE id = :id', ['id' => $userId]);
        self::assertSame(['email' => 'new.address@example.test', 'pending_email' => null], $row);
        self::assertSame(1, $this->auditCount('identity.user.email_change_requested', $userId));
        self::assertSame(1, $this->auditCount('identity.user.email_changed', $userId));
        self::assertFalse($this->isLoggedIn());

        $this->login('old.address@example.test');
        self::assertSame('/fr/login', $this->currentPath());
        $crawler = $this->login('new.address@example.test');
        self::assertSame('new.address@example.test', $crawler->filter('#account-email strong')->text());
    }

    public function testEmailChangeToATakenAddressRevealsNothingAndSendsNoLink(): void
    {
        $this->createUser('someone.else@example.test');
        $user = $this->createUser('curious@example.test');
        $crawler = $this->login('curious@example.test');

        $this->submitForm($crawler, '#email-form', [
            'change_email_form[newEmail]' => 'someone.else@example.test',
            'change_email_form[currentPassword]' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/fr/account');
        self::assertCount(0, $this->queuedEmails());
        $crawler = $this->followAll();
        // Meme message que pour une adresse libre.
        self::assertStringContainsString($this->trans('account.email.change_requested'), $this->flashText($crawler));
        self::assertNull($this->row('SELECT pending_email FROM app_user WHERE id = :id', ['id' => $user->getId()->toRfc4122()])['pending_email'] ?? null);
    }

    public function testClosingTheAccountAnonymizesInvalidatesAllSessionsAndIsAudited(): void
    {
        $org = $this->createOrganization('agence-close');
        $this->addMember($this->createUser('owner.close@example.test'), $org, OrganizationRole::Owner);
        $user = $this->createUser('leaving@example.test');
        $membership = $this->addMember($user, $org, OrganizationRole::Agent);
        $userId = $user->getId()->toRfc4122();

        // Session 1 (autre appareil), conservee de cote.
        $this->login('leaving@example.test');
        $otherDevice = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($otherDevice);

        // Session 2 : fermeture.
        $this->client->restart();
        $crawler = $this->login('leaving@example.test');
        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => self::PASSWORD,
            'close_account_form[confirm]' => true,
        ]);
        self::assertResponseRedirects('/fr/login');
        $crawler = $this->followAll();
        self::assertStringContainsString($this->trans('account.close.done'), $this->flashText($crawler));
        self::assertFalse($this->isLoggedIn());

        // Anonymisation : plus aucune donnee personnelle, l'identifiant reste pour l'audit.
        $row = $this->row('SELECT email, pending_email, password, display_name, totp_secret, closed_at FROM app_user WHERE id = :id', ['id' => $userId]);
        self::assertIsArray($row);
        self::assertSame('deleted-'.$userId.'@anonymized.invalid', $row['email']);
        self::assertNull($row['password']);
        self::assertNull($row['display_name']);
        self::assertNull($row['totp_secret']);
        self::assertNotNull($row['closed_at']);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM app_user WHERE email = :e', ['e' => 'leaving@example.test']));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM membership WHERE id = :id', ['id' => $membership->getId()->toRfc4122()]));
        self::assertSame(1, $this->auditCount('identity.user.closed', $userId));
        self::assertSame(1, $this->auditCount('identity.member.left', $userId, $org->getId()->toRfc4122()));

        // L'autre session est invalidee elle aussi.
        $this->client->getCookieJar()->set(new Cookie('MOCKSESSID', $otherDevice->getValue()));
        $this->client->request('GET', '/fr/account');
        self::assertResponseRedirects('/fr/login');

        // Plus de connexion possible avec l'ancienne adresse.
        $this->login('leaving@example.test');
        self::assertSame('/fr/login', $this->currentPath());
    }

    public function testLastOwnerCannotCloseTheAccount(): void
    {
        $org = $this->createOrganization('agence-solo');
        $user = $this->createUser('solo.owner@example.test');
        $this->addMember($user, $org, OrganizationRole::Owner);
        $crawler = $this->login('solo.owner@example.test');

        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => self::PASSWORD,
            'close_account_form[confirm]' => true,
        ]);
        self::assertResponseRedirects('/fr/account');
        self::assertStringContainsString($this->trans('account.close.last_owner'), $this->flashText($this->followAll()));
        self::assertSame('solo.owner@example.test', $this->row('SELECT email FROM app_user WHERE id = :id', ['id' => $user->getId()->toRfc4122()])['email'] ?? null);
        self::assertSame(0, $this->auditCount('identity.user.closed'));
        self::assertTrue($this->isLoggedIn());
    }

    public function testClosingRequiresPasswordAndValidCsrfToken(): void
    {
        $user = $this->createUser('careful@example.test');
        $crawler = $this->login('careful@example.test');

        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => 'not-my-password',
            'close_account_form[confirm]' => true,
        ]);
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/fr/account/close', ['close_account_form' => [
            'currentPassword' => self::PASSWORD,
            'confirm' => '1',
            '_token' => 'forged',
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($this->trans('form.csrf_invalid'), (string) $this->client->getResponse()->getContent());

        self::assertNull($this->row('SELECT closed_at FROM app_user WHERE id = :id', ['id' => $user->getId()->toRfc4122()])['closed_at'] ?? null);
        self::assertSame(0, $this->auditCount('identity.user.closed'));
        self::assertTrue($this->isLoggedIn());
    }
}
