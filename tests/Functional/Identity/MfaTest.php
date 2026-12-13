<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Infrastructure\Security\TotpSecretCipher;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * MFA TOTP (scheb/2fa) : obligatoire pour les admins, activation par cle + lien otpauth:// confirmee
 * par un code, codes de secours haches, connexion en 2 etapes avec un code calcule dans le test.
 * La sonde /admin/_probe n'existe qu'en environnement de test (config/routes/identity_test.yaml).
 */
final class MfaTest extends IdentityWebTestCase
{
    public function testAdminWithoutMfaIsForcedToEnrollAndCannotReachAdmin(): void
    {
        $this->createUser('admin.nomfa@example.test', true, [RoleCatalog::ROLE_ADMIN]);

        $crawler = $this->login('admin.nomfa@example.test');
        self::assertSame('/fr/account/security', $this->currentPath());
        self::assertSame($this->trans('identity.mfa.required_notice'), trim($crawler->filter('#mfa-required')->text()));
        self::assertSame('disabled', $crawler->filter('#mfa-status')->attr('data-status'));

        foreach (['/admin/_probe', '/fr/account', '/fr/organizations'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(303, $path);
            self::assertStringEndsWith('/account/security', (string) $this->client->getResponse()->headers->get('Location'));
            self::assertStringNotContainsString('admin-probe-ok', (string) $this->client->getResponse()->getContent());
        }

        // Un admin ne peut pas desactiver le MFA (aucun formulaire, route refusee).
        $this->client->request('GET', '/fr/account/security');
        self::assertSelectorNotExists('#mfa-disable-form');
    }

    public function testNonAdminCannotReachAdmin(): void
    {
        $this->createUser('plain.user@example.test');
        $this->login('plain.user@example.test');

        $this->client->request('GET', '/admin/_probe');
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorNotExists('#admin-probe');
    }

    public function testEnrollmentThenTwoStepLoginWithComputedTotpCode(): void
    {
        $admin = $this->createUser('admin.mfa@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $adminId = $admin->getId()->toRfc4122();
        $crawler = $this->login('admin.mfa@example.test');

        // 1. Demarrage : cle a saisir + lien otpauth://, aucun service externe de QR code.
        $this->submitForm($crawler, '#mfa-start-form');
        $crawler = $this->followAll();
        self::assertSame('pending', $crawler->filter('#mfa-status')->attr('data-status'));
        $secret = str_replace(' ', '', $crawler->filter('#mfa-secret')->text());
        self::assertMatchesRegularExpression('/^[A-Z2-7]{16,}$/', $secret);
        $otpauth = (string) $crawler->filter('#mfa-otpauth')->attr('href');
        self::assertStringStartsWith('otpauth://totp/', $otpauth);
        self::assertStringContainsString('secret='.$secret, $otpauth);
        self::assertStringContainsString('issuer=eMable', $otpauth);
        self::assertCount(0, $crawler->filter('img'), 'Aucune image (QR) chargee depuis un service tiers.');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        // Pas encore actif : /admin toujours inaccessible.
        $this->client->request('GET', '/admin/_probe');
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->client->request('GET', '/fr/account/security');

        // 2. Mauvais code : refuse, MFA toujours en attente.
        $this->submitForm($crawler, '#mfa-confirm-form', ['mfa_confirm_form[code]' => self::wrongCode($secret)]);
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->client->getCrawler();
        self::assertStringContainsString($this->trans('identity.mfa.code_invalid'), $crawler->filter('#mfa_confirm_form_code_error')->text());
        self::assertSame('pending', $crawler->filter('#mfa-status')->attr('data-status'));

        // 3. Bon code : MFA actif, 10 codes de secours affiches une fois, seules les empreintes en base.
        $this->submitForm($crawler, '#mfa-confirm-form', ['mfa_confirm_form[code]' => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $codes = $this->client->getCrawler()->filter('#backup-codes code')->each(static fn (Crawler $c): string => $c->text());
        self::assertCount(10, $codes);
        $row = $this->row('SELECT totp_enabled_at, backup_code_hashes FROM app_user WHERE id = :id', ['id' => $adminId]);
        self::assertIsArray($row);
        self::assertNotNull($row['totp_enabled_at']);
        foreach ($codes as $code) {
            self::assertStringNotContainsString(str_replace('-', '', $code), (string) $row['backup_code_hashes']);
        }
        self::assertSame(1, $this->auditCount('identity.mfa.enabled', $adminId));
        self::assertSame(1, $this->auditCount('identity.mfa.enrollment_started', $adminId));

        $this->client->request('GET', '/admin/_probe');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#admin-probe', 'admin-probe-ok');

        // 4. Nouvelle connexion : mot de passe puis 2e facteur.
        $this->logout();
        $crawler = $this->login('admin.mfa@example.test');
        self::assertSame('/fr/2fa', $this->currentPath());
        // 2e facteur en cours : /admin renvoie vers /2fa (cible memorisee pour apres le code).
        $this->client->request('GET', '/admin/_probe');
        self::assertResponseRedirects();
        self::assertSelectorNotExists('#admin-probe');
        $crawler = $this->followAll();
        self::assertSame('/fr/2fa', $this->currentPath());

        // L3-l : le secret n'est JAMAIS en clair en base ; la cle saisie dans l'application reste dechiffrable.
        $stored = (string) $this->connection->fetchOne('SELECT totp_secret FROM app_user WHERE id = :id', ['id' => $adminId]);
        self::assertStringStartsWith('v1:test1:', $stored);
        self::assertStringNotContainsString($secret, $stored);
        self::assertSame($secret, $this->cipher()->decrypt($stored));

        // Mauvais code : reste sur le 2e facteur.
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::wrongCode($secret)]);
        $crawler = $this->followAll();
        self::assertSame('/fr/2fa', $this->currentPath());
        self::assertCount(1, $crawler->filter('#mfa-error'));

        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::totpCode($secret)]);
        $this->followAll();
        self::assertSame('/admin/_probe', $this->currentPath());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#admin-probe', 'admin-probe-ok');
        self::assertSame(1, $this->auditCount('identity.mfa.enabled', $adminId));

        // 5. Code de secours : utilisable une seule fois.
        $this->logout();
        $crawler = $this->login('admin.mfa@example.test');
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => $codes[0]]);
        $this->followAll();
        self::assertSame('/fr/account', $this->currentPath());
        $this->logout();
        $crawler = $this->login('admin.mfa@example.test');
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => $codes[0]]);
        $this->followAll();
        self::assertSame('/fr/2fa', $this->currentPath());
    }

    /**
     * L3-l, echec ferme : un secret encore EN CLAIR en base (migration des secrets pas lancee) n'est jamais accepte
     * comme secret TOTP, meme avec le bon code ; l'acces admin reste ferme et le secret ne fuit pas dans la reponse.
     */
    public function testLegacyPlaintextSecretIsNeverAcceptedAndNothingLeaks(): void
    {
        $user = $this->createUser('mfa.legacy@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $user->startTotpEnrollment($secret); // en clair : etat d'avant la migration
        $user->confirmTotp(new \DateTimeImmutable());
        $this->em->flush();

        $crawler = $this->login('mfa.legacy@example.test');
        self::assertSame('/fr/2fa', $this->currentPath());
        $this->client->catchExceptions(true);
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::totpCode($secret)]);
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        $this->followAll();

        self::assertNotSame('/admin/_probe', $this->currentPath());
        $this->client->request('GET', '/admin/_probe');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('admin-probe-ok', (string) $this->client->getResponse()->getContent());
    }

    public function testMfaFormsRequireCsrfToken(): void
    {
        $user = $this->createUser('mfa.csrf@example.test');
        $this->login('mfa.csrf@example.test');

        $this->client->request('POST', '/fr/account/security/totp/start', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $row = $this->row('SELECT totp_secret FROM app_user WHERE id = :id', ['id' => $user->getId()->toRfc4122()]);
        self::assertIsArray($row);
        self::assertNull($row['totp_secret']);
    }

    public function testRegularUserCanDisableMfaWithPasswordAndCode(): void
    {
        $user = $this->createUser('mfa.optional@example.test');
        $crawler = $this->login('mfa.optional@example.test');
        $crawler = $this->client->request('GET', '/fr/account/security');
        $this->submitForm($crawler, '#mfa-start-form');
        $crawler = $this->followAll();
        $secret = str_replace(' ', '', $crawler->filter('#mfa-secret')->text());
        $this->submitForm($crawler, '#mfa-confirm-form', ['mfa_confirm_form[code]' => self::totpCode($secret)]);

        $crawler = $this->client->request('GET', '/fr/account/security');
        self::assertSame('enabled', $crawler->filter('#mfa-status')->attr('data-status'));
        $this->submitForm($crawler, '#mfa-disable-form', [
            'mfa_disable_form[currentPassword]' => self::PASSWORD,
            'mfa_disable_form[code]' => self::totpCode($secret),
        ]);
        $crawler = $this->followAll();
        self::assertSame('disabled', $crawler->filter('#mfa-status')->attr('data-status'));
        self::assertSame(1, $this->auditCount('identity.mfa.disabled', $user->getId()->toRfc4122()));
    }

    public function testSecurityPageHasNoDuplicateHtmlIdsWhileEnrollingAndOnceEnabled(): void
    {
        $this->createUser('mfa.ids@example.test');
        $this->login('mfa.ids@example.test');
        $crawler = $this->client->request('GET', '/fr/account/security');
        $this->submitForm($crawler, '#mfa-start-form');
        $crawler = $this->followAll();

        // En cours d'activation : formulaire de confirmation ET de desactivation sur la meme page.
        self::assertCount(1, $crawler->filter('#mfa-confirm-form'));
        self::assertCount(1, $crawler->filter('#mfa-disable-form'));
        self::assertSame([], self::duplicateIds($crawler), 'Identifiants HTML dupliques (en cours d\'activation).');
        self::assertCount(1, $crawler->filter('#mfa_confirm_form_code'));
        self::assertCount(1, $crawler->filter('#mfa_disable_form_code'));

        $secret = str_replace(' ', '', $crawler->filter('#mfa-secret')->text());
        $this->submitForm($crawler, '#mfa-confirm-form', ['mfa_confirm_form[code]' => self::totpCode($secret)]);

        // Actif : formulaires "codes de secours" ET "desactiver".
        $crawler = $this->client->request('GET', '/fr/account/security');
        self::assertCount(1, $crawler->filter('#mfa-backup-form'));
        self::assertCount(1, $crawler->filter('#mfa-disable-form'));
        self::assertSame([], self::duplicateIds($crawler), 'Identifiants HTML dupliques (MFA actif).');
        self::assertCount(1, $crawler->filter('#mfa_backup_form_code'));
        self::assertCount(1, $crawler->filter('#mfa_disable_form_code'));
        // Chaque etiquette designe un champ existant et unique.
        foreach ($crawler->filter('label[for]')->each(static fn (Crawler $l): string => (string) $l->attr('for')) as $target) {
            self::assertCount(1, $crawler->filter('[id="'.$target.'"]'), 'label for="'.$target.'"');
        }
    }

    /**
     * @return list<string> identifiants presents plus d'une fois dans la page
     */
    private static function duplicateIds(Crawler $crawler): array
    {
        $ids = $crawler->filter('[id]')->each(static fn (Crawler $n): string => (string) $n->attr('id'));

        return array_keys(array_filter(array_count_values($ids), static fn (int $count): bool => $count > 1));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function languages(): iterable
    {
        yield 'arabe (RTL)' => ['ar', 'rtl'];
        yield 'anglais' => ['en', 'ltr'];
        yield 'francais' => ['fr', 'ltr'];
    }

    #[DataProvider('languages')]
    public function testSecondFactorPageKeepsTheLanguageAndDirectionOfTheLogin(string $locale, string $direction): void
    {
        $user = $this->createUser('mfa.lang.'.$locale.'@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $user->startTotpEnrollment($this->cipher()->encrypt($secret));
        $user->confirmTotp(new \DateTimeImmutable());
        $this->em->flush();

        $crawler = $this->client->request('GET', '/'.$locale.'/login');
        $this->client->submit($crawler->filter('form[action="/'.$locale.'/login"]')->form(['_username' => 'mfa.lang.'.$locale.'@example.test', '_password' => self::PASSWORD]));
        $crawler = $this->followAll();

        self::assertSame('/'.$locale.'/2fa', $this->currentPath());
        self::assertSame($locale, $crawler->filter('html')->attr('lang'));
        self::assertSame($direction, $crawler->filter('html')->attr('dir'));
        self::assertSame($this->trans('identity.mfa.login.title', [], 'messages', $locale), trim($crawler->filter('h1')->text()));
        self::assertCount(1, $crawler->filter('form[action="/'.$locale.'/2fa_check"]'));

        // Mauvais code : on reste sur la page de la MEME langue ; bon code : on arrive dans l'espace de cette langue.
        $this->submitForm($crawler, 'form[action="/'.$locale.'/2fa_check"]', ['_auth_code' => self::wrongCode($secret)]);
        $crawler = $this->followAll();
        self::assertSame('/'.$locale.'/2fa', $this->currentPath());
        self::assertSame($direction, $crawler->filter('html')->attr('dir'));
        $this->submitForm($crawler, 'form[action="/'.$locale.'/2fa_check"]', ['_auth_code' => self::totpCode($secret)]);
        $this->followAll();
        self::assertStringStartsWith('/'.$locale.'/', $this->currentPath());
    }

    public function testBareSecondFactorPathNoLongerExists(): void
    {
        foreach (['/2fa', '/2fa_check'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testSecondFactorAttemptsAreThrottledAndEvenTheRightCodeIsRefusedOnceBlocked(): void
    {
        $user = $this->createUser('mfa.brute@example.test', true, [RoleCatalog::ROLE_ADMIN]);
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $user->startTotpEnrollment($this->cipher()->encrypt($secret));
        $user->confirmTotp(new \DateTimeImmutable());
        $this->em->flush();

        $crawler = $this->login('mfa.brute@example.test');
        self::assertSame('/fr/2fa', $this->currentPath());

        // Plafond : 5 essais (mauvais codes) puis blocage.
        for ($i = 1; $i <= 5; ++$i) {
            $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::wrongCode($secret)]);
            $crawler = $this->followAll();
            self::assertSame('/fr/2fa', $this->currentPath(), 'essai '.$i);
        }

        // 6e essai AVEC LE BON CODE : refuse par le limiteur du pare-feu (login_throttling s'applique aussi a l'authentificateur du 2e facteur).
        $this->submitForm($crawler, 'form[action="/fr/2fa_check"]', ['_auth_code' => self::totpCode($secret)]);
        $crawler = $this->followAll();
        self::assertSame('/fr/2fa', $this->currentPath());
        self::assertCount(1, $crawler->filter('#mfa-error'));

        $this->client->request('GET', '/admin/_probe');
        self::assertResponseRedirects();
        self::assertSelectorNotExists('#admin-probe');
    }

    private function cipher(): TotpSecretCipher
    {
        $cipher = static::getContainer()->get(TotpSecretCipher::class);
        self::assertInstanceOf(TotpSecretCipher::class, $cipher);

        return $cipher;
    }

    private static function wrongCode(string $secret): string
    {
        return str_pad((string) (((int) self::totpCode($secret) + 500000) % 1000000), 6, '0', \STR_PAD_LEFT);
    }
}
