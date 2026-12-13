<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Flags;

use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;

/**
 * L3-j : ecran des drapeaux (lecture du corps de page, ecriture auditee, refus d'une portee invalide).
 */
final class FlagsScreenTest extends AdminWebTestCase
{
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

    public function testInvalidScopeShowsAnErrorAndWritesNothing(): void
    {
        $this->loginAs($this->createPlatformUser('super.flags2@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $this->client->request('GET', '/fr/admin/flags');
        $token = $this->csrfToken('admin_flag_cms');

        foreach ([['organization', 'not-a-uuid'], ['country', 'TUN'], ['bogus', ''], ['role', 'admin'], ['global', 'FR']] as [$scope, $value]) {
            $this->client->request('POST', '/fr/admin/flags/cms', ['_token' => $token, 'scope' => $scope, 'scope_value' => $value, 'enabled' => '1']);
            self::assertResponseRedirects('/fr/admin/flags');
            self::assertCount(1, $this->client->followRedirect()->filter('.alert--error'), $scope);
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
}
