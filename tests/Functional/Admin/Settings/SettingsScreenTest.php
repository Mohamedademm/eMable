<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Settings;

use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Functional\Admin\Support\TestLabels;

/**
 * L3-i : ecran des parametres (corps de page, ecriture auditee avant/apres, refus des valeurs hors bornes).
 */
final class SettingsScreenTest extends AdminWebTestCase
{
    use TestLabels;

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
        // L'erreur est AU CHAMP (422), pas un bandeau generique : voir testAnInvalidValueIsReportedAtTheField...
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->client->getCrawler()->filter('.alert--error'));

        // Une cle inconnue n'a pas de champ : message d'ecran, redirection.
        $token = $this->csrfToken('admin_setting_not.declared');
        $this->client->request('POST', '/fr/admin/settings/not.declared', ['_token' => $token, 'value' => '1']);
        self::assertResponseRedirects('/fr/admin/settings');
        self::assertCount(1, $this->client->followRedirect()->filter('.alert--error'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM setting'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.setting.changed'"));
    }

    public function testAnInvalidValueIsReportedAtTheFieldWithItsRangeAndTheTypedValue(): void
    {
        $this->loginAs($this->createPlatformUser('super.settings3@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $crawler = $this->client->request('GET', '/fr/admin/settings');

        // Plage affichee des l'ouverture de l'ecran, reliee au champ.
        $range = $crawler->filter('#value-listing-expiry_days-range');
        self::assertCount(1, $range);
        self::assertNotSame('', (string) $range->attr('data-min'));
        self::assertNotSame('', (string) $range->attr('data-max'));
        self::assertStringContainsString('value-listing-expiry_days-range', (string) $crawler->filter('#value-listing-expiry_days')->attr('aria-describedby'));
        self::assertNull($crawler->filter('#value-listing-expiry_days')->attr('aria-invalid'));

        $this->submitForm($crawler, '#setting-listing-expiry_days form', ['value' => '9999']);
        $crawler = $this->client->getCrawler();

        self::assertResponseStatusCodeSame(422);
        $input = $crawler->filter('#value-listing-expiry_days');
        self::assertSame('true', $input->attr('aria-invalid'));
        self::assertSame('9999', $input->attr('value'), 'la saisie est conservee');
        $describedBy = explode(' ', (string) $input->attr('aria-describedby'));
        self::assertContains('value-listing-expiry_days-error', $describedBy);
        self::assertContains('value-listing-expiry_days-range', $describedBy);
        $error = $crawler->filter('#value-listing-expiry_days-error');
        self::assertCount(1, $error);
        self::assertSame('alert', $error->attr('role'));
        self::assertSame('admin.settings.error.out_of_range', $error->attr('data-error-code'));
        self::assertStringContainsString($this->trans('admin.settings.key.listing.expiry_days'), $error->text(), 'le nom du parametre est dans l\'erreur');
        // Un seul champ en erreur, et pas de bandeau generique.
        self::assertCount(1, $crawler->filter('[aria-invalid="true"]'));
        self::assertCount(0, $crawler->filter('.alert--error'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM setting'));

        // Texte non numerique : meme traitement (code different), saisie conservee, echappee.
        $this->submitForm($crawler, '#setting-listing-expiry_days form', ['value' => '<b>abc</b>']);
        $crawler = $this->client->getCrawler();
        self::assertResponseStatusCodeSame(422);
        self::assertSame('admin.settings.error.invalid_value', $crawler->filter('#value-listing-expiry_days-error')->attr('data-error-code'));
        self::assertStringNotContainsString('<b>abc</b>', (string) $this->client->getResponse()->getContent());
    }

    public function testRepeatedSaveButtonsNameTheirSetting(): void
    {
        $this->addTestLabels(['admin.settings.action.save_named' => 'SAVE {name}', 'admin.settings.key.listing.expiry_days' => 'NAME-EXPIRY']);
        $this->loginAs($this->createPlatformUser('super.settings4@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));

        $crawler = $this->client->request('GET', '/fr/admin/settings');

        self::assertSame('SAVE NAME-EXPIRY', $crawler->filter('#setting-listing-expiry_days button[type="submit"]')->attr('aria-label'));
        $labels = $crawler->filter('#admin-settings-list button[type="submit"]')->each(static fn ($b): string => (string) $b->attr('aria-label'));
        self::assertSame($labels, array_values(array_unique($labels)), 'chaque bouton a un nom accessible distinct');
        self::assertNotContains('', $labels);
    }
}
