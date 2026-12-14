<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Flags;

use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Functional\Admin\Support\TestLabels;

/**
 * L3-j : ecran des drapeaux (lecture du corps de page, ecriture auditee, refus d'une portee invalide).
 */
final class FlagsScreenTest extends AdminWebTestCase
{
    use TestLabels;

    public function testSuperAdminEnablesAFlagAndTheBodyAndTheAuditShowIt(): void
    {
        $actor = $this->createPlatformUser('super.flags@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $this->loginAs($actor);

        $crawler = $this->client->request('GET', '/fr/admin/flags');
        self::assertResponseIsSuccessful();
        self::assertSame('0', $crawler->filter('#flag-monetization')->attr('data-enabled'));
        self::assertCount(4, $crawler->filter('#admin-flags-list > li'));

        $this->submitForm($crawler, '#flag-monetization form', ['scope' => 'global', 'scope_value' => '', 'enabled' => '1']);
        self::assertResponseRedirects('/fr/admin/flags');
        $crawler = $this->client->followRedirect();
        self::assertSame('1', $crawler->filter('#flag-monetization')->attr('data-enabled'));
        self::assertSame('0', $crawler->filter('#flag-cms')->attr('data-enabled'));
        self::assertCount(1, $crawler->filter('.alert--success'));

        $context = json_decode((string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'admin.flag.changed' AND actor_id = :a", ['a' => $actor->getId()->toRfc4122()]), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame('monetization', $context['flag']);
        self::assertNull($context['before']);
        self::assertTrue($context['after']);
    }

    public function testInvalidScopeIsReportedAtTheFaultyFieldKeepsTheInputAndWritesNothing(): void
    {
        $this->loginAs($this->createPlatformUser('super.flags2@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $this->client->request('GET', '/fr/admin/flags');
        $token = $this->csrfToken('admin_flag_cms');

        // [portee, valeur, champ fautif]
        foreach ([['organization', 'not-a-uuid', 'scope_value'], ['country', 'TUN', 'scope_value'], ['bogus', '', 'scope'], ['role', 'admin', 'scope_value'], ['global', 'FR', 'scope_value']] as [$scope, $value, $field]) {
            $crawler = $this->client->request('POST', '/fr/admin/flags/cms', ['_token' => $token, 'scope' => $scope, 'scope_value' => $value, 'enabled' => '0']);
            self::assertResponseStatusCodeSame(422, $scope);

            // Erreur AU champ (pas de bandeau generique), annoncee, reliee au champ, avec le nom du drapeau.
            $error = $crawler->filter('#flag-cms-error');
            self::assertCount(1, $error, $scope);
            self::assertSame('alert', $error->attr('role'));
            self::assertSame($field, $error->attr('data-field-error'));
            self::assertSame('admin.flags.error.invalid_scope', $error->attr('data-error-code'));
            self::assertStringContainsString($this->trans('admin.flags.key.cms'), $error->text(), $scope);
            self::assertCount(0, $crawler->filter('.alert--error'), $scope);
            $invalid = $crawler->filter('#flag-cms [aria-invalid="true"]');
            self::assertCount(1, $invalid, $scope);
            self::assertSame('scope' === $field ? 'flag-cms-scope' : 'flag-cms-value', $invalid->attr('id'));
            self::assertContains('flag-cms-error', explode(' ', (string) $invalid->attr('aria-describedby')));
            // Saisie conservee.
            self::assertSame($value, $crawler->filter('#flag-cms-value')->attr('value'), $scope);
            self::assertSame('0', $crawler->filter('#flag-cms-enabled option[selected]')->attr('value'), $scope);
            // Les autres drapeaux n'affichent aucune erreur.
            self::assertCount(1, $crawler->filter('.field__error'));
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM feature_flag'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.flag.changed'"));
    }

    public function testUnknownFlagKeyIsRefusedByTheScreen(): void
    {
        $this->loginAs($this->createPlatformUser('super.flags3@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $this->client->request('GET', '/fr/admin/flags');
        $token = $this->csrfToken('admin_flag_ghost_module');

        $this->client->request('POST', '/fr/admin/flags/ghost_module', ['_token' => $token, 'enabled' => '1', 'scope' => 'global']);
        self::assertResponseRedirects('/fr/admin/flags');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM feature_flag'));
    }

    public function testRepeatedSaveButtonsNameTheirFeature(): void
    {
        $this->addTestLabels(['admin.flags.action.save_named' => 'SAVE {name}', 'admin.flags.key.cms' => 'NAME-CMS']);
        $this->loginAs($this->createPlatformUser('super.flags4@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));

        $crawler = $this->client->request('GET', '/fr/admin/flags');

        self::assertSame('SAVE NAME-CMS', $crawler->filter('#flag-cms button[type="submit"]')->attr('aria-label'));
        $labels = $crawler->filter('#admin-flags-list button[type="submit"]')->each(static fn ($b): string => (string) $b->attr('aria-label'));
        self::assertCount(4, $labels);
        self::assertSame($labels, array_values(array_unique($labels)), 'chaque bouton a un nom accessible distinct');
    }
}
