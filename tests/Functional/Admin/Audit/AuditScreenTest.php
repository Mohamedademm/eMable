<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Audit;

use App\Identity\Domain\RoleCatalog;
use App\Shared\Domain\Audit\AuditLog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L3-k : ecran d'audit en LECTURE SEULE, IP reservee a admin.audit.view_ip, valeurs echappees, curseur, export refuse.
 */
final class AuditScreenTest extends AdminWebTestCase
{
    private const IP = '203.0.113.77';

    public function testIpIsVisibleOnlyWithTheDedicatedPermission(): void
    {
        $this->insert('admin.screen.ip');

        $this->loginAs($this->createPlatformUser('admin.noip@example.test', [RoleCatalog::ROLE_ADMIN]));
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.ip');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#audit-table');
        self::assertStringNotContainsString(self::IP, (string) $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('#audit-table th:nth-child(6)');

        $this->loginAs($this->createPlatformUser('super.ip@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.ip');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::IP, (string) $this->client->getResponse()->getContent());
    }

    public function testDisplayingIpsIsAuditedOncePerSessionAndNeverWithoutThePermission(): void
    {
        $this->insert('admin.screen.consulted');

        $noIp = $this->createPlatformUser('admin.noip.consulted@example.test', [RoleCatalog::ROLE_ADMIN]);
        $this->loginAs($noIp);
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.consulted');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.audit.consulted'"), 'Sans IP affichee : aucune ligne.');

        $super = $this->createPlatformUser('super.consulted@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]);
        $this->loginAs($super);
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.consulted');
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.consulted');
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.none');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.audit.consulted' AND actor_id = :a", ['a' => $super->getId()->toRfc4122()]));
        self::assertStringNotContainsString(self::IP, (string) $this->connection->fetchOne("SELECT context::text FROM audit_log WHERE action = 'admin.audit.consulted'"));
    }

    public function testStoredValuesAreEscapedNeverRenderedAsHtml(): void
    {
        $payload = '<script>alert(1)</script><img src=x onerror=alert(2)>';
        $this->insert('admin.screen.xss', ['note' => $payload], subjectId: $payload);

        $this->loginAs($this->createPlatformUser('admin.xss@example.test', [RoleCatalog::ROLE_ADMIN]));
        $this->client->request('GET', '/fr/admin/audit?action=admin.screen.xss');
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)', $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)', $body);
        self::assertSelectorNotExists('#audit-table img');
    }

    public function testCursorLinkLeadsToTheRemainingRowsExactlyOnce(): void
    {
        for ($i = 0; $i < 53; ++$i) {
            $this->insert('admin.screen.page', ['n' => $i], at: new \DateTimeImmutable('2026-11-01 00:00:00+00:00'), subjectId: 'row-'.$i);
        }
        $this->loginAs($this->createPlatformUser('admin.page@example.test', [RoleCatalog::ROLE_ADMIN]));

        $crawler = $this->client->request('GET', '/fr/admin/audit?action=admin.screen.page');
        $first = $crawler->filter('#audit-table tbody tr')->each(static fn ($row): string => (string) $row->attr('data-audit-id'));
        self::assertCount(50, $first);
        $next = $crawler->filter('#audit-next');
        self::assertCount(1, $next);

        $crawler = $this->client->request('GET', (string) $next->attr('href'));
        self::assertResponseIsSuccessful();
        $second = $crawler->filter('#audit-table tbody tr')->each(static fn ($row): string => (string) $row->attr('data-audit-id'));
        self::assertCount(3, $second);
        self::assertSelectorNotExists('#audit-next');
        self::assertCount(53, array_unique([...$first, ...$second]));
        // Le filtre est conserve dans le lien du curseur (sinon la page 2 melangerait d'autres actions).
        self::assertStringContainsString('action=admin.screen.page', (string) $next->attr('href'));
    }

    public function testFiltersAndInvalidInputs(): void
    {
        $actor = Uuid::v7();
        $this->insert('admin.screen.filter.failed', actor: $actor);
        $this->insert('admin.screen.filter.ok', actor: $actor);
        $this->insert('admin.screen.filter.ok', actor: Uuid::v7());
        $this->loginAs($this->createPlatformUser('admin.filter@example.test', [RoleCatalog::ROLE_ADMIN]));

        $crawler = $this->client->request('GET', '/fr/admin/audit?action=admin.screen.filter&actor='.$actor->toRfc4122().'&outcome=failure');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#audit-table tbody tr'));

        foreach (['actor=not-a-uuid' => 'actor', 'from=2026-13-45' => 'from', 'until=garbage' => 'until', 'outcome=maybe' => 'outcome', 'cursor=%25%25%25' => 'cursor'] as $query => $field) {
            $crawler = $this->client->request('GET', '/fr/admin/audit?'.$query);
            self::assertResponseStatusCodeSame(422, $query);
            self::assertCount(1, $crawler->filter('#audit-errors [data-field="'.$field.'"]'), $query);
        }
    }

    public function testThereIsNoWriteOrExportPath(): void
    {
        $this->insert('admin.screen.export');
        $this->loginAs($this->createPlatformUser('super.export@example.test', [RoleCatalog::ROLE_SUPER_ADMIN]));

        foreach (['/fr/admin/audit?format=csv', '/fr/admin/audit?export=1&_format=json'] as $url) {
            $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'text/csv, application/json']);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('text/html', (string) $this->client->getResponse()->headers->get('Content-Type'), $url);
        }
        foreach (['/fr/admin/audit/export', '/fr/admin/audit.csv', '/fr/admin/audit/export.csv'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->client->request($method, '/fr/admin/audit', ['_token' => 'x']);
            self::assertResponseStatusCodeSame(405, $method);
        }

        $routes = array_filter($this->adminRoutes(), static fn ($route, string $name): bool => str_starts_with($name, 'admin_audit'), \ARRAY_FILTER_USE_BOTH);
        foreach ($routes as $name => $route) {
            self::assertSame(['GET'], $route->getMethods(), $name.' doit etre en lecture seule.');
        }
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.screen.export'"));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function insert(string $action, array $context = [], ?Uuid $actor = null, ?\DateTimeImmutable $at = null, ?string $subjectId = null): void
    {
        $this->em->persist(new AuditLog($action, $at ?? new \DateTimeImmutable(), $actor ?? Uuid::v7(), null, 'test', $subjectId ?? 'x', $context, self::IP));
        $this->em->flush();
    }
}
