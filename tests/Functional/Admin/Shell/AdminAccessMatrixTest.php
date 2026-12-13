<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Shell;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use Symfony\Component\Routing\Route;

/**
 * L3-e : matrice role x permission x route du back-office. Une table ECRITE A LA MAIN (litteraux, independante de
 * RoleCatalog et des attributs : si le catalogue ou un attribut derivait, la table ne suivrait pas et le test serait rouge)
 * fait foi pour les routes connues ; une matrice GENERIQUE parcourt le routeur : table a la main si la route y figure,
 * sinon permissions DECLAREES (route future de 3.C couverte sans toucher a ce fichier ; l'y ajouter la fige a la main).
 *
 * Les POST portent un jeton CSRF VALIDE : un 403 ne peut alors venir que de la garde de permission (avec un jeton
 * invalide, le controleur refuserait de toute facon et la garde pourrait etre retiree sans que le test rougisse).
 */
final class AdminAccessMatrixTest extends AdminWebTestCase
{
    private const PLAIN = 'PLAIN';

    /** @var list<string> */
    private const ALL = ['ROLE_MODERATOR', 'ROLE_SUPPORT', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];

    /**
     * Route => roles autorises (tout autre role plateforme et l'utilisateur ordinaire recoivent 403).
     * Ecrit a la main : moderateur/support = entree seule ; admin = + audit ; super-admin = + parametres, drapeaux.
     */
    private const EXPECTED = [
        'admin_home' => ['ROLE_MODERATOR', 'ROLE_SUPPORT', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin_audit' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin_settings' => ['ROLE_SUPER_ADMIN'],
        'admin_setting_set' => ['ROLE_SUPER_ADMIN'],
        'admin_flags' => ['ROLE_SUPER_ADMIN'],
        'admin_flag_set' => ['ROLE_SUPER_ADMIN'],
    ];

    public function testEveryAdminRouteDeclaresAPermission(): void
    {
        $router = static::getContainer()->get('router');
        $checked = 0;
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $path = rawurldecode($route->getPath());
            $isAdmin = str_starts_with($name, 'admin_') || 1 === preg_match('#^/(\{_locale\}|fr|ar|en)/admin(/|$)#', $path);
            if (!$isAdmin) {
                continue;
            }
            ++$checked;
            $permissions = $this->declaredPermissions($route);
            self::assertNotSame([], $permissions, \sprintf('La route d\'administration "%s" (%s) ne declare aucune permission (#[RequiresPermission]).', $name, $route->getPath()));
            foreach ($permissions as $permission) {
                self::assertTrue($permission->isPlatformScoped(), \sprintf('La route "%s" exige une permission non plateforme : %s.', $name, $permission->value));
            }
        }
        self::assertGreaterThanOrEqual(6, $checked, 'Le routeur doit exposer les routes du socle back-office.');
    }

    public function testHandWrittenRoleMatrix(): void
    {
        $users = $this->usersByRole();
        $routes = $this->adminRoutes();

        foreach (self::EXPECTED as $routeName => $allowedRoles) {
            self::assertArrayHasKey($routeName, $routes);
            $route = $routes[$routeName];
            $url = $this->sampleUrl($routeName, $route);
            $method = $this->methodOf($route);
            foreach ([...self::ALL, self::PLAIN] as $role) {
                $this->loginAs($users[$role]);
                $status = $this->send($method, $routeName, $route, $url);
                $allowed = \in_array($role, $allowedRoles, true);
                // Autorise : GET = 200, POST (jeton valide, cle d'exemple inconnue : rien n'est ecrit) = redirection 302.
                $expected = $allowed ? ('GET' === $method ? 200 : 302) : 403;
                self::assertSame($expected, $status, \sprintf('%s %s sur %s', $role, $method, $routeName));
                if (200 === $expected) {
                    $this->assertNoInlineCode((string) $this->client->getResponse()->getContent(), $routeName);
                }
            }
        }
    }

    public function testGenericMatrixFollowsTheHandWrittenTableThenTheDeclaredPermissions(): void
    {
        $users = $this->usersByRole();
        foreach ($this->adminRoutes() as $name => $route) {
            $permissions = $this->declaredPermissions($route);
            $url = $this->sampleUrl($name, $route);
            $method = $this->methodOf($route);

            foreach ([...self::ALL, self::PLAIN] as $role) {
                $granted = self::PLAIN !== $role && (
                    isset(self::EXPECTED[$name])
                        ? \in_array($role, self::EXPECTED[$name], true)
                        : array_reduce(
                            $permissions,
                            static fn (bool $all, Permission $p): bool => $all && RoleCatalog::platformRolesGrant([$role], $p),
                            true,
                        )
                );
                $this->loginAs($users[$role]);
                $status = $this->send($method, $name, $route, $url);
                $context = \sprintf('%s %s %s', $role, $method, $name);
                if ($granted) {
                    self::assertNotSame(403, $status, $context);
                    self::assertNotSame(303, $status, $context.' : redirige vers le MFA alors que le MFA est actif');
                } else {
                    self::assertSame(403, $status, $context);
                }
            }
        }
    }

    public function testAnonymousIsRedirectedToTheLoginOnEveryAdminRoute(): void
    {
        foreach ($this->adminRoutes() as $name => $route) {
            $url = $this->sampleUrl($name, $route);
            foreach (['GET', 'POST'] as $method) {
                if ([] !== $route->getMethods() && !\in_array($method, $route->getMethods(), true)) {
                    continue;
                }
                $this->client->request($method, $url, ['_token' => 'x']);
                $response = $this->client->getResponse();
                self::assertTrue($response->isRedirect(), \sprintf('%s %s : anonyme non redirige (%d)', $method, $name, $response->getStatusCode()));
                self::assertStringContainsString('/login', (string) $response->headers->get('Location'), $name);
                self::assertStringNotContainsString('admin-', (string) $response->getContent(), $name);
            }
        }
    }

    public function testAdminResponsesAreNeverCacheableNorIndexable(): void
    {
        $users = $this->usersByRole();
        $this->loginAs($users[RoleCatalog::ROLE_SUPER_ADMIN]);

        $responses = [];
        foreach (['/fr/admin', '/fr/admin/audit', '/fr/admin/settings', '/fr/admin/flags'] as $url) {
            $this->client->request('GET', $url);
            $responses['200 '.$url] = $this->client->getResponse();
        }
        $this->client->request('GET', '/fr/admin/does-not-exist');
        $responses['404'] = $this->client->getResponse();
        $this->loginAs($users[self::PLAIN]);
        $this->client->request('GET', '/fr/admin');
        $responses['403'] = $this->client->getResponse();
        $this->loginAs($users[RoleCatalog::ROLE_MODERATOR]);
        $this->client->request('GET', '/fr/admin/settings');
        $responses['403 permission'] = $this->client->getResponse();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/fr/admin');
        $responses['302 anonymous'] = $this->client->getResponse();

        foreach ($responses as $label => $response) {
            $label = (string) $label;
            $cacheControl = (string) $response->headers->get('Cache-Control');
            self::assertStringContainsString('no-store', $cacheControl, $label);
            self::assertStringContainsString('private', $cacheControl, $label);
            self::assertStringNotContainsString('public', $cacheControl, $label);
            self::assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'), $label);
            if ($response->getStatusCode() < 400) { // pages d'erreur (404/403) sans en-tete CSP : constat sur SecurityHeadersSubscriber, hors perimetre 3.A
                self::assertStringContainsString("script-src 'self' 'nonce-", (string) $response->headers->get('Content-Security-Policy'), $label);
            }
        }
    }

    public function testWritingWithoutThePermissionOrWithABadCsrfTokenChangesNothing(): void
    {
        $users = $this->usersByRole();

        // Super-admin : jeton valide -> ecrit (preuve que la requete est bien formee) ; jeton invalide -> 403, rien d'ecrit.
        $this->loginAs($users[RoleCatalog::ROLE_SUPER_ADMIN]);
        $this->client->request('GET', '/fr/admin/settings');
        $setting = ['value' => '30'];
        $this->client->request('POST', '/fr/admin/settings/listing.expiry_days', $setting + ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM setting'));
        $this->client->request('POST', '/fr/admin/settings/listing.expiry_days', $setting + ['_token' => $this->csrfToken('admin_setting_listing.expiry_days')]);
        self::assertResponseRedirects('/fr/admin/settings');
        self::assertSame('30', $this->connection->fetchOne("SELECT value FROM setting WHERE setting_key = 'listing.expiry_days'"));

        // Admin (sans admin.settings.manage) avec un jeton VALIDE : 403 par la permission, et rien ne change.
        $this->loginAs($users[RoleCatalog::ROLE_ADMIN]);
        $this->client->request('GET', '/fr/admin');
        $token = $this->csrfToken('admin_setting_listing.expiry_days');
        $this->client->request('POST', '/fr/admin/settings/listing.expiry_days', ['value' => '999', '_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('30', $this->connection->fetchOne("SELECT value FROM setting WHERE setting_key = 'listing.expiry_days'"));

        $flagToken = $this->csrfToken('admin_flag_monetization');
        $this->client->request('POST', '/fr/admin/flags/monetization', ['enabled' => '1', 'scope' => 'global', '_token' => $flagToken]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM feature_flag'));
    }

    private function methodOf(Route $route): string
    {
        return [] === $route->getMethods() || \in_array('GET', $route->getMethods(), true) ? 'GET' : $route->getMethods()[0];
    }

    /**
     * Envoie la requete ; un POST porte un jeton CSRF VALIDE de l'utilisateur connecte (jamais « bidon »), pour qu'un
     * 403 prouve la garde de permission et non le refus du jeton.
     */
    private function send(string $method, string $name, Route $route, string $url): int
    {
        if ('GET' === $method) {
            $this->client->request('GET', $url);

            return $this->client->getResponse()->getStatusCode();
        }

        $this->client->request('GET', '/fr/admin'); // ouvre la session du navigateur de test (jeton CSRF stocke dedans)
        $this->client->request($method, $url, ['_token' => $this->csrfToken($this->csrfTokenIdOf($name, $route, $url)), 'value' => '1', 'enabled' => '1', 'scope' => 'global']);

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Identifiant de jeton de la route d'ecriture : `csrfTokenId($cle)` statique du controleur (cle = dernier segment).
     */
    private function csrfTokenIdOf(string $name, Route $route, string $url): string
    {
        $controller = $route->getDefault('_controller');
        $class = \is_string($controller) ? explode('::', $controller, 2)[0] : '';
        self::assertTrue(
            class_exists($class) && method_exists($class, 'csrfTokenId'),
            \sprintf('Route d\'ecriture "%s" : le controleur doit exposer csrfTokenId() pour que la matrice envoie un jeton valide.', $name),
        );
        $key = basename((string) parse_url($url, \PHP_URL_PATH));

        return $class::csrfTokenId($key);
    }

    /**
     * @return array<string, \App\Identity\Domain\User>
     */
    private function usersByRole(): array
    {
        $users = [];
        foreach (self::ALL as $role) {
            $users[$role] = $this->createPlatformUser(strtolower($role).'.matrix@example.test', [$role]);
        }
        $users[self::PLAIN] = $this->createUser('plain.matrix@example.test');

        return $users;
    }

    /**
     * Permissions declarees par #[RequiresPermission] sur la classe ou la methode du controleur de la route.
     *
     * @return list<Permission>
     */
    private function declaredPermissions(Route $route): array
    {
        $controller = $route->getDefault('_controller');
        if (!\is_string($controller)) {
            return [];
        }
        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        if (!class_exists($class)) {
            return [];
        }

        $reflections = [new \ReflectionClass($class)];
        if (method_exists($class, $method)) {
            $reflections[] = new \ReflectionMethod($class, $method);
        }

        $permissions = [];
        foreach ($reflections as $reflection) {
            foreach ($reflection->getAttributes(RequiresPermission::class) as $attribute) {
                $permissions[] = $attribute->newInstance()->permission;
            }
        }

        return $permissions;
    }
}
