<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Settings;

use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;

/**
 * L3-i : ecran des parametres (corps de page, ecriture auditee avant/apres, refus des valeurs hors bornes).
 */
final class SettingsScreenTest extends AdminWebTestCase
{
    public function testSuperAdminChangesASettingAndTheBodyAndTheAuditShowIt(): void
    {
        $actor = $this->createPlatformUser('super.settings@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $this->loginAs($actor);

        $crawler = $this->client->request('GET', '/fr/admin/settings');
        self::assertResponseIsSuccessful();
        self::assertSame('90', $crawler->filter('#value-listing-expiry_days')->attr('value'));
        self::assertSame('1', $crawler->filter('#setting-listing-expiry_days')->attr('data-default'));

        $this->submitForm($crawler, '#setting-listing-expiry_days form', ['value' => '45']);
        self::assertResponseRedirects('/fr/admin/settings');
        $crawler = $this->client->followRedirect();
        self::assertSame('45', $crawler->filter('#value-listing-expiry_days')->attr('value'));
        self::assertSame('0', $crawler->filter('#setting-listing-expiry_days')->attr('data-default'));
        self::assertCount(1, $crawler->filter('.alert--success'));

        $context = json_decode((string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'admin.setting.changed' AND actor_id = :a", ['a' => $actor->getId()->toRfc4122()]), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame('90', $context['before']);
        self::assertSame('45', $context['after']);
    }

    public function testOutOfRangeAndUnknownValuesAreRefusedWithAnErrorMessage(): void
    {
        $this->loginAs($this->createPlatformUser('super.settings2@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $crawler = $this->client->request('GET', '/fr/admin/settings');

        $this->submitForm($crawler, '#setting-listing-expiry_days form', ['value' => '9999']);
        self::assertResponseRedirects('/fr/admin/settings');
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('.alert--error'));
        self::assertSame('90', $crawler->filter('#value-listing-expiry_days')->attr('value'));

        $token = $this->csrfToken('admin_setting_not.declared');
        $this->client->request('POST', '/fr/admin/settings/not.declared', ['_token' => $token, 'value' => '1']);
        self::assertResponseRedirects('/fr/admin/settings');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM setting'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.setting.changed'"));
    }
}
