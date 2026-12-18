<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Users;

use App\Admin\Users\Application\UserAdminError;
use App\Admin\Users\Application\UserAdminService;
use App\Admin\Users\Ui\ChangeRoleController;
use App\Admin\Users\Ui\ReinstateUserController;
use App\Admin\Users\Ui\ResetSecondFactorController;
use App\Admin\Users\Ui\SendPasswordResetController;
use App\Admin\Users\Ui\SuspendUserController;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * L3-g : gestion des comptes par la plateforme (suspension, reactivation, lien de reinitialisation, second facteur, role).
 * Base de TEST (transaction annulee), adresses en @example.test, aucun e-mail reel (file Messenger en memoire).
 */
final class UserAdminTest extends AdminWebTestCase
{
    public function testSuspendedUserSessionIsInvalidated(): void
    {
        $super = $this->createPlatformUser('users.super.session@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $victim = $this->createUser('users.victim.session@example.test');

        // Session OUVERTE de la victime, conservee (cookies) pour la rejouer apres la suspension.
        $this->loginFresh($victim);
        $this->client->request('GET', '/fr/account');
        self::assertResponseIsSuccessful();
        $victimCookies = $this->client->getCookieJar()->all();

        // L'administrateur suspend par l'ecran (CSRF propre a l'action et au compte).
        $this->loginFresh($super);
        $this->client->request('GET', '/fr/admin/users/'.$victim->getId()->toRfc4122());
        $this->client->request('POST', '/fr/admin/users/suspend/'.$victim->getId()->toRfc4122(), [
            '_token' => $this->csrfToken(SuspendUserController::csrfTokenId($victim->getId()->toRfc4122())),
            'reason' => 'Signalement verifie',
        ]);
        self::assertResponseRedirects('/fr/admin/users/'.$victim->getId()->toRfc4122());
        $crawler = $this->client->followRedirect();
        self::assertSame('suspended', $crawler->filter('#admin-user-details')->attr('data-status'));
        self::assertCount(1, $crawler->filter('.alert--success'));
        self::assertNotNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $victim->getId()->toRfc4122()])['suspended_at']);
        $audit = $this->fetch("SELECT context, actor_id FROM audit_log WHERE action = 'admin.user.suspended' AND subject_id = :i", ['i' => $victim->getId()->toRfc4122()]);
        self::assertSame($super->getId()->toRfc4122(), $audit['actor_id']);
        self::assertSame('Signalement verifie', json_decode((string) $audit['context'], true, 8, \JSON_THROW_ON_ERROR)['reason']);

        // La session deja ouverte est refusee a la requete suivante : redirection vers la connexion, aucune donnee de compte.
        $this->client->getCookieJar()->clear();
        foreach ($victimCookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/fr/account');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertStringNotContainsString($victim->getEmail(), (string) $this->client->getResponse()->getContent());

        // Et la connexion avec le BON mot de passe est refusee.
        $this->client->getCookieJar()->clear();
        $this->submitLogin($victim->getEmail());
        $this->followAll();
        self::assertFalse($this->isLoggedIn(), 'Un compte suspendu ne doit pas pouvoir se connecter.');

        // Reactivation : la connexion revient, mais l'ANCIENNE session (ouverte avant la suspension) reste revoquee.
        $this->loginFresh($super);
        $this->client->request('GET', '/fr/admin/users/'.$victim->getId()->toRfc4122());
        $this->client->request('POST', '/fr/admin/users/reinstate/'.$victim->getId()->toRfc4122(), [
            '_token' => $this->csrfToken(ReinstateUserController::csrfTokenId($victim->getId()->toRfc4122())),
        ]);
        self::assertResponseRedirects();
        self::assertNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $victim->getId()->toRfc4122()])['suspended_at']);
        self::assertSame(1, $this->auditCount('admin.user.reinstated', $super->getId()->toRfc4122()));

        $this->client->getCookieJar()->clear();
        foreach ($victimCookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        self::assertFalse($this->isLoggedIn(), 'Une session ouverte avant la suspension ne doit pas revivre a la reactivation.');

        $this->client->getCookieJar()->clear();
        $this->login($victim->getEmail());
        self::assertTrue($this->isLoggedIn(), 'Apres reactivation, une NOUVELLE connexion fonctionne.');
    }

    public function testLastSuperAdminCannotBeSuspendedOrDemoted(): void
    {
        $actor = $this->createPlatformUser('users.super.a@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createPlatformUser('users.super.b@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $actorId = $actor->getId()->toRfc4122();
        $targetId = $target->getId()->toRfc4122();
        $service = static::getContainer()->get(UserAdminService::class);

        // Course : une autre requete vient de valider la suspension de l'acteur. Son objet en memoire (charge avant) la
        // croit encore active : seul le controle SOUS VERROU voit que la cible est le DERNIER super-administrateur actif.
        $this->connection->executeStatement('UPDATE app_user SET suspended_at = now() WHERE id = :i', ['i' => $actorId]);

        try {
            $service->suspend($actor, $target, 'test');
            self::fail('Le dernier SUPER_ADMIN actif ne doit pas pouvoir etre suspendu.');
        } catch (UserAdminError $error) {
            self::assertSame('admin.users.error.last_super_admin', $error->getErrorCode());
        }
        self::assertNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $targetId])['suspended_at']);

        try {
            $service->changePlatformRole($actor, $target, RoleCatalog::ROLE_MODERATOR);
            self::fail('Le dernier SUPER_ADMIN actif ne doit pas pouvoir etre retrograde.');
        } catch (UserAdminError $error) {
            self::assertSame('admin.users.error.last_super_admin', $error->getErrorCode());
        }
        self::assertSame('["ROLE_SUPER_ADMIN"]', preg_replace('/\s+/', '', (string) $this->fetch('SELECT roles FROM app_user WHERE id = :i', ['i' => $targetId])['roles']));
        self::assertSame(0, $this->auditCount('admin.user.suspended'));
        self::assertSame(0, $this->auditCount('admin.user.role_changed'));

        // Temoin : avec un SECOND super-administrateur actif, la meme suspension aboutit.
        $this->createPlatformUser('users.super.c@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $service->suspend($actor, $target, 'test');
        self::assertNotNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $targetId])['suspended_at']);
    }

    public function testLastSuperAdminCannotCloseTheirOwnAccount(): void
    {
        $only = $this->createPlatformUser('users.super.close.a@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $id = $only->getId()->toRfc4122();
        $this->loginFresh($only);

        // Seul super-administrateur actif : la fermeture en libre-service est refusee, le compte et la session restent.
        $crawler = $this->client->request('GET', '/fr/account');
        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => self::PASSWORD,
            'close_account_form[confirm]' => true,
        ]);
        self::assertResponseRedirects('/fr/account');
        self::assertStringContainsString($this->trans('account.close.last_super_admin'), $this->flashText($this->followAll()));
        $row = $this->fetch('SELECT email, closed_at, roles FROM app_user WHERE id = :i', ['i' => $id]);
        self::assertNull($row['closed_at'], 'Le dernier SUPER_ADMIN n\'a pas ete ferme.');
        self::assertSame('users.super.close.a@example.test', $row['email'], 'Le compte n\'est pas anonymise.');
        self::assertStringContainsString('ROLE_SUPER_ADMIN', (string) $row['roles']);
        self::assertSame(0, $this->auditCount('identity.user.closed'));
        self::assertTrue($this->isLoggedIn());

        // Temoin : avec un SECOND super-administrateur actif, la meme fermeture aboutit.
        $this->createPlatformUser('users.super.close.b@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $crawler = $this->client->request('GET', '/fr/account');
        $this->submitForm($crawler, '#close-form', [
            'close_account_form[currentPassword]' => self::PASSWORD,
            'close_account_form[confirm]' => true,
        ]);
        self::assertResponseRedirects('/fr/login');
        self::assertNotNull($this->fetch('SELECT closed_at FROM app_user WHERE id = :i', ['i' => $id])['closed_at']);
        self::assertSame(1, $this->auditCount('identity.user.closed'));
    }

    public function testAdminCannotActOnSuperAdmin(): void
    {
        $admin = $this->createPlatformUser('users.admin.guard@example.test', [RoleCatalog::ROLE_ADMIN]);
        $super = $this->createPlatformUser('users.super.guard@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $moderator = $this->createPlatformUser('users.moderator.guard@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $superId = $super->getId()->toRfc4122();
        $this->loginFresh($admin);

        // Par l'ecran : jeton valide, permission accordee (admin.users.manage), mais la cible est protegee.
        $page = $this->client->request('GET', '/fr/admin/users/'.$superId);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('#admin-user-actions'), 'Aucune action proposee sur un SUPER_ADMIN a un ADMIN.');
        $this->client->request('POST', '/fr/admin/users/suspend/'.$superId, ['_token' => $this->csrfToken(SuspendUserController::csrfTokenId($superId)), 'reason' => 'x']);
        self::assertResponseRedirects('/fr/admin/users/'.$superId);
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('.alert--error'));
        self::assertNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $superId])['suspended_at']);

        $this->client->request('POST', '/fr/admin/users/password-reset/'.$superId, ['_token' => $this->csrfToken(SendPasswordResetController::csrfTokenId($superId))]);
        self::assertResponseRedirects();
        self::assertSame([], $this->queuedEmails(), 'Aucun lien de reinitialisation pour un SUPER_ADMIN demande par un ADMIN.');
        self::assertSame(0, $this->auditCount('admin.user.password_reset_sent'));

        // Par le service : chaque action est refusee avec le meme code (entites rechargees : le gestionnaire a ete reinitialise entre les requetes).
        $service = static::getContainer()->get(UserAdminService::class);
        $admin = $this->reload($admin);
        $super = $this->reload($super);
        $moderator = $this->reload($moderator);
        foreach ([
            'suspend' => static fn (UserAdminService $s, User $a, User $t) => $s->suspend($a, $t),
            'reinstate' => static fn (UserAdminService $s, User $a, User $t) => $s->reinstate($a, $t),
            'password reset' => static fn (UserAdminService $s, User $a, User $t) => $s->sendPasswordReset($a, $t),
        ] as $label => $action) {
            try {
                $action($service, $admin, $super);
                self::fail($label.' : un ADMIN ne doit pas agir sur un SUPER_ADMIN.');
            } catch (UserAdminError $error) {
                self::assertSame('admin.users.error.super_admin_protected', $error->getErrorCode(), $label);
            }
        }

        // Temoin : le meme ADMIN suspend normalement un moderateur.
        $service->suspend($admin, $moderator, 'test');
        self::assertNotNull($this->fetch('SELECT suspended_at FROM app_user WHERE id = :i', ['i' => $moderator->getId()->toRfc4122()])['suspended_at']);
    }

    public function testMfaResetNeedsSuperAdminAndNotifiesTheUser(): void
    {
        $admin = $this->createPlatformUser('users.admin.mfa@example.test', [RoleCatalog::ROLE_ADMIN]);
        $super = $this->createPlatformUser('users.super.mfa@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createPlatformUser('users.target.mfa@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $target->changeLocale('ar');
        $target->regenerateBackupCodes();
        $this->em->flush();
        $id = $target->getId()->toRfc4122();
        $secretBefore = (string) $this->fetch('SELECT totp_secret FROM app_user WHERE id = :i', ['i' => $id])['totp_secret'];
        self::assertNotSame('', $secretBefore);

        // Session ouverte du moderateur (second facteur franchi), rejouee ensuite.
        $this->loginFresh($target);
        $this->client->request('GET', '/fr/admin');
        self::assertResponseIsSuccessful();
        $targetCookies = $this->client->getCookieJar()->all();

        // ADMIN : permission admin.users.manage mais PAS admin.roles.manage => 403, rien ne change (jeton valide).
        $this->loginFresh($admin);
        $this->client->request('GET', '/fr/admin');
        $token = $this->csrfToken(ResetSecondFactorController::csrfTokenId($id));
        $this->client->request('GET', '/fr/admin/users/mfa-reset/'.$id);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/fr/admin/users/mfa-reset/'.$id, ['_token' => $token, 'confirm_email' => $target->getEmail()]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($secretBefore, $this->fetch('SELECT totp_secret FROM app_user WHERE id = :i', ['i' => $id])['totp_secret']);

        // SUPER_ADMIN : page de confirmation (GET sans effet), puis mauvaise adresse retapee => refus.
        $this->loginFresh($super);
        $page = $this->client->request('GET', '/fr/admin/users/mfa-reset/'.$id);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('form#form-mfa-reset input[name="confirm_email"]'));
        self::assertSame($secretBefore, $this->fetch('SELECT totp_secret FROM app_user WHERE id = :i', ['i' => $id])['totp_secret'], 'Le GET de confirmation ne change rien.');

        $token = $this->csrfToken(ResetSecondFactorController::csrfTokenId($id));
        $this->client->request('POST', '/fr/admin/users/mfa-reset/'.$id, ['_token' => $token, 'confirm_email' => 'autre@example.test']);
        self::assertResponseRedirects('/fr/admin/users/'.$id);
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('.alert--error'));
        self::assertSame($secretBefore, $this->fetch('SELECT totp_secret FROM app_user WHERE id = :i', ['i' => $id])['totp_secret']);
        self::assertSame(0, $this->auditCount('admin.user.mfa_reset'));

        // Bonne adresse (casse libre) => second facteur efface, audit, e-mail d'alerte au compte, dans SA langue.
        $this->client->request('POST', '/fr/admin/users/mfa-reset/'.$id, ['_token' => $token, 'confirm_email' => strtoupper($target->getEmail())]);
        self::assertResponseRedirects('/fr/admin/users/'.$id);
        $emails = $this->queuedEmails();
        $state = $this->fetch('SELECT totp_secret, totp_enabled_at, backup_code_hashes FROM app_user WHERE id = :i', ['i' => $id]);
        self::assertNull($state['totp_secret']);
        self::assertNull($state['totp_enabled_at']);
        self::assertSame([], json_decode((string) $state['backup_code_hashes'], true, 4, \JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->auditCount('admin.user.mfa_reset', $super->getId()->toRfc4122()));

        self::assertCount(1, $emails);
        self::assertSame($target->getEmail(), self::recipient($emails[0]), 'L\'alerte part vers le compte concerne, pas vers l\'administrateur.');
        $html = (string) $emails[0]->getHtmlBody();
        self::assertStringContainsString('lang="ar"', $html);
        self::assertStringContainsString('dir="rtl"', $html);
        self::assertStringNotContainsString(self::TOTP_SECRET, $html);
        self::assertStringNotContainsString($secretBefore, $html);
        self::assertStringNotContainsString('http', $html, 'L\'alerte ne contient aucun lien.');

        // La session ouverte du moderateur est revoquee.
        $this->client->getCookieJar()->clear();
        foreach ($targetCookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/fr/admin');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testRoleChangeIsSuperAdminOnlyAuditedAndRevokesSessions(): void
    {
        $admin = $this->createPlatformUser('users.admin.role@example.test', [RoleCatalog::ROLE_ADMIN]);
        $super = $this->createPlatformUser('users.super.role@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createPlatformUser('users.target.role@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $unverified = $this->createUser('users.unverified.role@example.test', false);
        $id = $target->getId()->toRfc4122();
        $role = fn (string $userId): string => (string) preg_replace('/\s+/', '', (string) $this->connection->fetchOne('SELECT roles FROM app_user WHERE id = :i', ['i' => $userId]));

        $this->loginFresh($target);
        $this->client->request('GET', '/fr/admin');
        $targetCookies = $this->client->getCookieJar()->all();

        // ADMIN (sans admin.roles.manage) : 403 avec un jeton valide.
        $this->loginFresh($admin);
        $this->client->request('GET', '/fr/admin');
        $this->client->request('POST', '/fr/admin/users/role/'.$id, ['_token' => $this->csrfToken(ChangeRoleController::csrfTokenId($id)), 'role' => RoleCatalog::ROLE_ADMIN]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('["ROLE_MODERATOR"]', $role($id));

        $this->loginFresh($super);
        $this->client->request('GET', '/fr/admin/users/'.$id);
        $post = fn (string $userId, string $value) => $this->client->request('POST', '/fr/admin/users/role/'.$userId, [
            '_token' => $this->csrfToken(ChangeRoleController::csrfTokenId($userId)),
            'role' => $value,
        ]);

        // Role inconnu, compte non verifie, soi-meme : refus avec message, rien ne change.
        $post($id, 'ROLE_ROOT');
        self::assertResponseRedirects();
        self::assertSame('["ROLE_MODERATOR"]', $role($id));
        $post($unverified->getId()->toRfc4122(), RoleCatalog::ROLE_SUPPORT);
        self::assertResponseRedirects();
        self::assertSame('[]', $role($unverified->getId()->toRfc4122()));
        $post($super->getId()->toRfc4122(), RoleCatalog::ROLE_MODERATOR);
        self::assertResponseRedirects();
        self::assertSame('["ROLE_SUPER_ADMIN"]', $role($super->getId()->toRfc4122()));
        self::assertSame(0, $this->auditCount('admin.user.role_changed'));

        // Changement valide : MODERATOR -> SUPPORT, audite avec avant/apres.
        $post($id, RoleCatalog::ROLE_SUPPORT);
        self::assertResponseRedirects('/fr/admin/users/'.$id);
        self::assertSame('["ROLE_SUPPORT"]', $role($id));
        $context = json_decode((string) $this->fetch("SELECT context FROM audit_log WHERE action = 'admin.user.role_changed' AND subject_id = :i", ['i' => $id])['context'], true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame(['ROLE_MODERATOR'], $context['before']);
        self::assertSame(['ROLE_SUPPORT'], $context['after']);

        // L'ancienne session (ouverte avec le role precedent) est revoquee.
        $this->client->getCookieJar()->clear();
        foreach ($targetCookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/fr/admin');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testEveryWriteIsAPostProtectedByAnActionAndAccountSpecificCsrfToken(): void
    {
        $super = $this->createPlatformUser('users.super.csrf@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $target = $this->createPlatformUser('users.target.csrf@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $id = $target->getId()->toRfc4122();
        $this->loginFresh($super);
        $this->client->request('GET', '/fr/admin/users/'.$id);

        $routes = [
            'suspend' => ['/fr/admin/users/suspend/'.$id, SuspendUserController::csrfTokenId($id)],
            'reinstate' => ['/fr/admin/users/reinstate/'.$id, ReinstateUserController::csrfTokenId($id)],
            'password-reset' => ['/fr/admin/users/password-reset/'.$id, SendPasswordResetController::csrfTokenId($id)],
            'role' => ['/fr/admin/users/role/'.$id, ChangeRoleController::csrfTokenId($id)],
            'mfa-reset' => ['/fr/admin/users/mfa-reset/'.$id, ResetSecondFactorController::csrfTokenId($id)],
        ];
        foreach ($routes as $name => [$url, $tokenId]) {
            // Pas de GET qui ecrit.
            if ('mfa-reset' !== $name) {
                $this->client->request('GET', $url);
                self::assertResponseStatusCodeSame(405, $name);
            }
            // Jeton falsifie, absent, ou jeton d'une AUTRE action : 403 et rien d'ecrit.
            foreach (['forged', '', $this->csrfToken('admin_user_other_'.$id)] as $bad) {
                $this->client->request('POST', $url, ['_token' => $bad, 'role' => RoleCatalog::ROLE_ADMIN, 'confirm_email' => $target->getEmail()]);
                self::assertResponseStatusCodeSame(403, $name);
            }
            self::assertNotSame('', $tokenId);
        }
        // Le jeton d'une action ne vaut pas pour une autre action du meme compte.
        $this->client->request('POST', $routes['suspend'][0], ['_token' => $this->csrfToken($routes['role'][1])]);
        self::assertResponseStatusCodeSame(403);

        $row = $this->fetch('SELECT suspended_at, roles, totp_secret FROM app_user WHERE id = :i', ['i' => $id]);
        self::assertNull($row['suspended_at']);
        self::assertNotNull($row['totp_secret']);
        self::assertSame('["ROLE_MODERATOR"]', preg_replace('/\s+/', '', (string) $row['roles']));
        self::assertSame([], $this->queuedEmails());
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.user.%'"));
    }

    public function testNobodyActsOnTheirOwnAccount(): void
    {
        $super = $this->createPlatformUser('users.super.self@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $this->createPlatformUser('users.super.other@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $id = $super->getId()->toRfc4122();
        $this->loginFresh($super);

        $page = $this->client->request('GET', '/fr/admin/users/'.$id);
        self::assertCount(1, $page->filter('#admin-user-self'));
        self::assertCount(0, $page->filter('#admin-user-actions'));

        $this->client->request('POST', '/fr/admin/users/suspend/'.$id, ['_token' => $this->csrfToken(SuspendUserController::csrfTokenId($id))]);
        self::assertResponseRedirects();
        $this->client->request('POST', '/fr/admin/users/mfa-reset/'.$id, ['_token' => $this->csrfToken(ResetSecondFactorController::csrfTokenId($id)), 'confirm_email' => $super->getEmail()]);
        self::assertResponseRedirects();
        $row = $this->fetch('SELECT suspended_at, totp_secret FROM app_user WHERE id = :i', ['i' => $id]);
        self::assertNull($row['suspended_at']);
        self::assertNotNull($row['totp_secret']);
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.user.%'"));
    }

    public function testPasswordResetSendsALinkToTheUserNeverThePassword(): void
    {
        $admin = $this->createPlatformUser('users.admin.reset@example.test', [RoleCatalog::ROLE_ADMIN]);
        $target = $this->createUser('users.target.reset@example.test');
        $id = $target->getId()->toRfc4122();
        $hashBefore = (string) $this->fetch('SELECT password FROM app_user WHERE id = :i', ['i' => $id])['password'];
        $this->loginFresh($admin);
        $this->client->request('GET', '/fr/admin/users/'.$id);

        $this->client->request('POST', '/fr/admin/users/password-reset/'.$id, ['_token' => $this->csrfToken(SendPasswordResetController::csrfTokenId($id))]);
        self::assertResponseRedirects('/fr/admin/users/'.$id);
        $emails = $this->queuedEmails();

        self::assertCount(1, $emails);
        self::assertSame($target->getEmail(), self::recipient($emails[0]));
        $link = $this->linkFrom($emails[0], 'reset-link');
        self::assertStringContainsString('/reset-password/reset/', $link);
        self::assertStringNotContainsString(self::PASSWORD, (string) $emails[0]->getHtmlBody());
        self::assertSame($hashBefore, $this->fetch('SELECT password FROM app_user WHERE id = :i', ['i' => $id])['password'], 'Le mot de passe actuel n\'est pas modifie.');
        self::assertSame(1, $this->auditCount('admin.user.password_reset_sent', $admin->getId()->toRfc4122()));
    }

    public function testListFiltersPaginationEscapingAndReadOnlyRole(): void
    {
        $support = $this->createPlatformUser('users.support.list@example.test', [RoleCatalog::ROLE_SUPPORT]);
        for ($i = 1; $i <= 27; ++$i) {
            $this->createUser(\sprintf('users.page%02d@example.test', $i));
        }
        $suspended = $this->createUser('users.suspendedone@example.test');
        $suspended->suspend(new \DateTimeImmutable());
        $evil = $this->createUser('users.evil@example.test');
        $evil->rename('<script>alert(1)</script>');
        $this->em->flush();
        $this->loginFresh($support);

        // Pagination : 25 par page, le reste page 2.
        $page1 = $this->client->request('GET', '/fr/admin/users?q=users.page');
        self::assertResponseIsSuccessful();
        self::assertSame('27', $page1->filter('#admin-users-count')->attr('data-total'));
        self::assertCount(25, $page1->filter('#admin-users-table tbody tr'));
        self::assertCount(1, $page1->filter('#admin-users-pagination a[rel="next"]'));
        $page2 = $this->client->request('GET', '/fr/admin/users?q=users.page&page=2');
        self::assertCount(2, $page2->filter('#admin-users-table tbody tr'));
        $outOfRange = $this->client->request('GET', '/fr/admin/users?q=users.page&page=999');
        self::assertCount(2, $outOfRange->filter('#admin-users-table tbody tr'), 'Une page hors limite est ramenee a la derniere.');

        // Les jokers LIKE saisis sont des caracteres ordinaires.
        $wild = $this->client->request('GET', '/fr/admin/users?q='.rawurlencode('users.page_1'));
        self::assertSame('0', $wild->filter('#admin-users-count')->attr('data-total'));
        $percent = $this->client->request('GET', '/fr/admin/users?q='.rawurlencode('%'));
        self::assertSame('0', $percent->filter('#admin-users-count')->attr('data-total'));

        // Filtres de statut et de role ; valeurs inconnues ignorees (pas d'erreur, pas d'injection).
        $byStatus = $this->client->request('GET', '/fr/admin/users?q=users.&status=suspended');
        self::assertSame('1', $byStatus->filter('#admin-users-count')->attr('data-total'));
        self::assertSame('suspended', $byStatus->filter('#admin-users-table tbody tr')->attr('data-status'));
        $byRole = $this->client->request('GET', '/fr/admin/users?q=users.&role='.RoleCatalog::ROLE_SUPPORT);
        self::assertSame('1', $byRole->filter('#admin-users-count')->attr('data-total'));
        $this->client->request('GET', "/fr/admin/users?role=x'%20OR%201=1--&status=zzz&page=-4");
        self::assertResponseIsSuccessful();

        // XSS stocke : le nom est echappe a la liste comme a la fiche.
        $this->client->request('GET', '/fr/admin/users?q=users.evil');
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        $this->client->request('GET', '/fr/admin/users/'.$evil->getId()->toRfc4122());
        $show = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $show);
        $this->assertNoInlineCode($show, 'fiche utilisateur');

        // Support : lecture seule (aucune action proposee, POST refuse), jamais de secret ni d'IP.
        $detail = $this->client->request('GET', '/fr/admin/users/'.$suspended->getId()->toRfc4122());
        self::assertCount(0, $detail->filter('#admin-user-actions'));
        self::assertCount(0, $detail->filter('.admin__main form'), 'Seul le bouton de deconnexion (navigation) est un formulaire.');
        $this->client->request('POST', '/fr/admin/users/reinstate/'.$suspended->getId()->toRfc4122(), ['_token' => $this->csrfToken(ReinstateUserController::csrfTokenId($suspended->getId()->toRfc4122()))]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/fr/admin/users?q=users.');
        $all = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('totp', strtolower($all));
        self::assertStringNotContainsString($support->getPassword() ?? 'no-password-hash', $all);
    }

    public function testServiceRefusesSuperAdminOnlyActionsToAnAdminEvenWithAValidTarget(): void
    {
        $admin = $this->createPlatformUser('users.admin.perm@example.test', [RoleCatalog::ROLE_ADMIN]);
        $target = $this->createUser('users.target.perm@example.test');
        $service = static::getContainer()->get(UserAdminService::class);

        foreach ([
            static fn () => $service->resetSecondFactor($admin, $target, $target->getEmail()),
            static fn () => $service->changePlatformRole($admin, $target, RoleCatalog::ROLE_MODERATOR),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('UserAdminError expected');
            } catch (UserAdminError $error) {
                self::assertSame('admin.users.error.forbidden', $error->getErrorCode());
            }
        }
        self::assertSame([], $this->reload($target)->getPlatformRoles());
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.user.%'"));
    }

    public function testClosedAccountsCannotBeManaged(): void
    {
        $super = $this->createPlatformUser('users.super.closed@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $closed = $this->createUser('users.closed@example.test');
        $closed->closeAndAnonymize(new \DateTimeImmutable());
        $this->em->flush();
        $service = static::getContainer()->get(UserAdminService::class);

        $this->expectException(UserAdminError::class);
        $this->expectExceptionMessage('closed');
        $service->suspend($super, $closed);
    }

    /**
     * Connexion dans une session NEUVE : loginUser() reutiliserait l'identifiant de session du cookie courant et ecraserait
     * la session conservee d'un autre utilisateur.
     */
    /**
     * Ligne reelle en base (SQL), qui doit exister.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function fetch(string $sql, array $params = []): array
    {
        $row = $this->row($sql, $params);
        assert(false !== $row, $sql);

        return $row;
    }

    private function reload(User $user): User
    {
        $reloaded = static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $reloaded);

        return $reloaded;
    }

    private function loginFresh(User $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->loginAs($user);
    }
}
