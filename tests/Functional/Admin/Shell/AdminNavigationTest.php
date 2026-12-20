<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Shell;

use App\Identity\Domain\RoleCatalog;

/**
 * L3-e : le menu n'affiche que les sections dont l'utilisateur a la PERMISSION (confort ; l'acces reel est refuse
 * par AdminPermissionGuard, voir AdminAccessMatrixTest).
 */
final class AdminNavigationTest extends AdminWebTestCase
{
    public function testMenuListsOnlyTheSectionsTheRoleMayOpen(): void
    {
        $expected = [
            // Sections de 3.C1 (moderation) et 3.C2 (tableau de bord, comptes, import des referentiels) comprises.
            RoleCatalog::ROLE_MODERATOR => ['admin_home', 'admin_dashboard', 'admin_moderation_queue'],
            RoleCatalog::ROLE_SUPPORT => ['admin_home', 'admin_dashboard', 'admin_users'],
            RoleCatalog::ROLE_ADMIN => ['admin_home', 'admin_dashboard', 'admin_moderation_queue', 'admin_users', 'admin_ref_hub', 'admin_audit'],
            RoleCatalog::ROLE_SUPER_ADMIN => ['admin_home', 'admin_dashboard', 'admin_moderation_queue', 'admin_users', 'admin_ref_hub', 'admin_audit', 'admin_settings', 'admin_flags'],
        ];

        foreach ($expected as $role => $routes) {
            $this->loginAs($this->createPlatformUser(strtolower($role).'.nav@example.test', [$role]));
            $crawler = $this->client->request('GET', '/fr/admin');
            self::assertResponseIsSuccessful($role);

            $hrefs = $crawler->filter('.admin-nav__link')->each(static fn ($link): string => (string) $link->attr('href'));
            $expectedHrefs = array_map(
                fn (string $route): string => static::getContainer()->get('router')->generate($route, ['_locale' => 'fr']),
                $routes,
            );
            self::assertSame($expectedHrefs, $hrefs, $role);
            self::assertCount(1, $crawler->filter('.admin-nav__link[aria-current="page"]'), $role);
        }
    }

    public function testEveryAdminScreenOffersALogoutForm(): void
    {
        $this->loginAs($this->createPlatformUser('logout.nav@example.test', [RoleCatalog::ROLE_MODERATOR]));
        $crawler = $this->client->request('GET', '/fr/admin');

        $form = $crawler->filter('.admin-nav form[action="/logout"]');
        self::assertCount(1, $form);
        self::assertSame('post', strtolower((string) $form->attr('method')));
        self::assertNotSame('', (string) $form->filter('input[name="_csrf_token"]')->attr('value'));
    }
}
