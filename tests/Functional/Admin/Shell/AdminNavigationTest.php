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
            RoleCatalog::ROLE_MODERATOR => ['admin_home'],
            RoleCatalog::ROLE_SUPPORT => ['admin_home'],
            RoleCatalog::ROLE_ADMIN => ['admin_home', 'admin_audit'],
            RoleCatalog::ROLE_SUPER_ADMIN => ['admin_home', 'admin_audit', 'admin_settings', 'admin_flags'],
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
}
