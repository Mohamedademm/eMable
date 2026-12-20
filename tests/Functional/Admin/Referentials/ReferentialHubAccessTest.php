<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Referentials;

use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;

/**
 * L4 : l'entree « Referentiels » du menu d'administration mene au hub (admin_ref_hub), qui lie les cinq referentiels
 * ET l'import des delegations. On lit le CORPS HTML (liens), pas seulement les codes HTTP.
 */
final class ReferentialHubAccessTest extends AdminWebTestCase
{
    public function testTheMenuEntryOpensTheHubWhichLinksEveryReferentialAndTheDelegationImport(): void
    {
        $this->loginAs($this->createPlatformUser('admin.hub@example.test', [RoleCatalog::ROLE_ADMIN]));
        $crawler = $this->client->request('GET', '/fr/admin');
        self::assertResponseIsSuccessful();

        $entry = $crawler->filter('.admin-nav__link[href="/fr/admin/referentials"]');
        self::assertCount(1, $entry, 'une entree du menu pointe vers le hub');
        self::assertSame($this->trans('admin.nav.referentials'), trim($entry->text()));
        self::assertCount(0, $crawler->filter('.admin-nav__link[href="/fr/admin/referentials/import"]'), 'plus de lien direct vers l\'import dans le menu');

        $hub = $this->client->click($entry->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $hub->filter('.admin-nav__link[aria-current="page"][href="/fr/admin/referentials"]'));
        foreach (ReferenceDataAdminKind::cases() as $kind) {
            $link = $hub->filter('#refdata-kind-'.$kind->singular().' h2 a');
            self::assertCount(1, $link, $kind->value);
            self::assertSame('/fr/admin/referentials/'.$kind->value, $link->attr('href'));
        }
        $import = $hub->filter('#refdata-kind-import h2 a');
        self::assertCount(1, $import, 'le hub lie l\'import des delegations');
        self::assertSame('/fr/admin/referentials/import', $import->attr('href'));

        $this->client->click($import->link());
        self::assertResponseIsSuccessful();
    }

    public function testAnAdminWithoutTheReferentialsPermissionSeesNoEntryAndCannotOpenTheHub(): void
    {
        $this->loginAs($this->createPlatformUser('support.hub@example.test', [RoleCatalog::ROLE_SUPPORT]));
        $crawler = $this->client->request('GET', '/fr/admin');
        self::assertCount(0, $crawler->filter('.admin-nav__link[href="/fr/admin/referentials"]'));
        $this->client->request('GET', '/fr/admin/referentials');
        self::assertResponseStatusCodeSame(403);
    }
}
