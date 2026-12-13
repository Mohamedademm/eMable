<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Shell;

use App\Identity\Domain\RoleCatalog;

/**
 * L3-e : sans second facteur ACTIF, aucune page du back-office n'est atteignable, pour tout role plateforme et
 * toute forme de requete. Les redirections ne laissent aucun effet de bord (aucun parametre ni drapeau ecrit).
 */
final class AdminMfaGuardTest extends AdminWebTestCase
{
    public function testAdminWithoutSecondFactorIsRedirectedOnEveryAdminRoute(): void
    {
        $urls = [];
        $allowed = [];
        foreach ($this->adminRoutes() as $name => $route) {
            $urls[$name] = $this->sampleUrl($name, $route);
            $allowed[$name] = $route->getMethods();
        }
        // Sonde de test non localisee, chemin encode (%61 = a) et chemin localise inconnu : meme garde.
        $urls['probe'] = '/admin/_probe';
        $allowed['probe'] = ['GET'];
        $allowed['encoded'] = ['GET'];
        $urls['encoded'] = '/fr/%61dmin';
        $urls['unknown'] = '/fr/admin/does-not-exist';

        foreach (self::platformRoles() as $role) {
            $user = $this->createPlatformUser(strtolower($role).'.nomfa@example.test', [$role], withMfa: false);
            $this->loginAs($user);

            foreach ($urls as $label => $url) {
                foreach (['GET', 'POST'] as $method) {
                    foreach ([[], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']] as $server) {
                        $context = \sprintf('%s %s %s (%s)', $role, $method, $url, $label);
                        $parameters = 'POST' === $method ? ['_token' => 'x', 'value' => '1', 'enabled' => '1', 'scope' => 'global'] : [];
                        $this->client->request($method, $url, $parameters, [], $server);

                        $response = $this->client->getResponse();
                        // 404 du routeur (chemin inconnu) : jamais atteint par un utilisateur sans MFA pour un chemin connu.
                        if ([] !== ($allowed[$label] ?? []) && !\in_array($method, $allowed[$label], true)) {
                            // Methode non prevue : refusee par le routeur lui-meme (405), avant tout controleur.
                            self::assertContains($response->getStatusCode(), [303, 405], $context);
                        } elseif ('probe' === $label && !\in_array($role, [RoleCatalog::ROLE_ADMIN, RoleCatalog::ROLE_SUPER_ADMIN], true)) {
                            // /admin nu (sonde du Lot 1) exige ROLE_ADMIN : moderateur et support y sont refuses (403) par le pare-feu.
                            self::assertContains($response->getStatusCode(), [303, 403], $context);
                        } elseif ('unknown' === $label) {
                            self::assertContains($response->getStatusCode(), [303, 404], $context);
                        } else {
                            self::assertSame(303, $response->getStatusCode(), $context);
                            self::assertStringEndsWith('/account/security', (string) $response->headers->get('Location'), $context);
                        }
                        self::assertStringNotContainsString('admin-probe-ok', (string) $response->getContent(), $context);
                        self::assertStringNotContainsString('admin-home-title', (string) $response->getContent(), $context);
                    }
                }
            }
        }

        // Aucune ecriture : aucun parametre, aucun drapeau, et un refus inscrit au journal.
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM setting'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM feature_flag'));
        self::assertGreaterThan(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.mfa.access_refused'"));
    }

    public function testRefusalIsAuditedOncePerRouteAndSession(): void
    {
        $user = $this->createPlatformUser('moderator.audit-once@example.test', [RoleCatalog::ROLE_MODERATOR], withMfa: false);
        $this->loginAs($user);

        for ($i = 0; $i < 4; ++$i) {
            $this->client->request('GET', '/fr/admin');
            self::assertResponseStatusCodeSame(303);
        }

        self::assertSame(1, $this->auditCount('admin.mfa.access_refused', $user->getId()->toRfc4122()));
    }

    public function testPlatformUserWithActiveSecondFactorEntersTheBackOffice(): void
    {
        $user = $this->createPlatformUser('moderator.mfa@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $this->loginAs($user);

        $this->client->request('GET', '/fr/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#admin-home-title');
        self::assertSame(0, $this->auditCount('admin.mfa.access_refused', $user->getId()->toRfc4122()));
    }

    public function testSecondFactorStillPendingNeverReachesTheBackOffice(): void
    {
        $this->createPlatformUser('moderator.pending@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $this->login('moderator.pending@example.test'); // mot de passe seul : code TOTP pas encore saisi
        self::assertSame('/fr/2fa', $this->currentPath());

        foreach (['GET' => '/fr/admin/settings', 'POST' => '/fr/admin/settings/listing.expiry_days'] as $method => $path) {
            $this->client->request($method, $path, ['_token' => 'x', 'value' => '1']);
            self::assertResponseRedirects(null, null, $method);
            self::assertStringContainsString('/2fa', (string) $this->client->getResponse()->headers->get('Location'));
            self::assertStringNotContainsString('admin-', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testPlatformRoleWithoutSecondFactorKeepsOrdinaryAccountPages(): void
    {
        // Le MFA du back-office n'enferme pas le moderateur ailleurs : son compte reste utilisable (il peut s'enroler).
        $user = $this->createPlatformUser('support.account@example.test', [RoleCatalog::ROLE_SUPPORT], withMfa: false);
        $this->loginAs($user);

        $this->client->request('GET', '/fr/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#mfa-status');
    }

    public function testAPostWithAValidCsrfTokenIsStillNotProcessedWithoutSecondFactor(): void
    {
        $user = $this->createPlatformUser('super.nomfa@example.test', [RoleCatalog::ROLE_SUPER_ADMIN], withMfa: false);
        $this->loginAs($user);
        $token = $this->csrfToken('admin_setting_listing.expiry_days');

        $this->client->request('POST', '/fr/admin/settings/listing.expiry_days', ['_token' => $token, 'value' => '30']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM setting WHERE setting_key = 'listing.expiry_days'"));
    }
}
