<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Shell;

use App\Identity\Domain\RoleCatalog;

/**
 * Point d'entree du back-office dans la navigation du compte : visible des seuls roles qui detiennent la permission
 * admin.access (jamais un ROLE_ en dur dans le gabarit). Confort : l'acces reel reste refuse par AdminPermissionGuard.
 */
final class AdminEntryLinkTest extends AdminWebTestCase
{
    private const SELECTOR = '.account-nav__link[href="/fr/admin"]';

    public function testPlatformRolesSeeTheAdministrationEntryInTheAccountNavigation(): void
    {
        foreach ([RoleCatalog::ROLE_MODERATOR, RoleCatalog::ROLE_SUPPORT, RoleCatalog::ROLE_ADMIN, RoleCatalog::ROLE_SUPER_ADMIN] as $role) {
            $this->loginAs($this->createPlatformUser(strtolower($role).'.entry@example.test', [$role]));
            $crawler = $this->client->request('GET', '/fr/account');
            self::assertResponseIsSuccessful($role);

            self::assertCount(1, $crawler->filter(self::SELECTOR), $role);
        }
    }

    public function testOrdinaryUsersDoNotSeeTheAdministrationEntry(): void
    {
        $this->loginAs($this->createUser('plain.entry@example.test'));
        $crawler = $this->client->request('GET', '/fr/account');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.account-nav__link')->count(), 'La navigation du compte doit etre rendue.');
        self::assertCount(0, $crawler->filter(self::SELECTOR));
        self::assertStringNotContainsString('/fr/admin', (string) $this->client->getResponse()->getContent());
    }
}
