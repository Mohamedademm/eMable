<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Audit;

use App\Identity\Domain\RoleCatalog;
use App\Shared\Domain\Audit\AuditLog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Functional\Admin\Support\TestLabels;
use Symfony\Component\Uid\Uuid;

/**
 * Journal d'audit : le code d'evenement est accompagne de son libelle (cle audit.event.<code>) et la date est localisee ;
 * le code brut reste visible (les filtres le prennent) mais n'est plus la seule information.
 */
final class AuditReadabilityTest extends AdminWebTestCase
{
    use TestLabels;

    public function testTheEventCodeHasALabelAndTheDateIsLocalised(): void
    {
        $this->addTestLabels(['audit.event.admin.user.suspended' => 'LABEL-SUSPENDED']);
        $this->em->persist(new AuditLog('admin.user.suspended', new \DateTimeImmutable('2026-12-14 09:05:07'), Uuid::v7(), null, 'user', 'subject-1', [], null));
        $this->em->persist(new AuditLog('admin.user.future_event', new \DateTimeImmutable('2026-12-14 09:05:08'), Uuid::v7(), null, 'user', 'subject-2', [], null));
        $this->em->flush();
        $this->loginAs($this->createPlatformUser('audit.read@example.test', [RoleCatalog::ROLE_ADMIN]));

        $crawler = $this->client->request('GET', '/fr/admin/audit?action=admin.user.suspended');
        self::assertResponseIsSuccessful();

        $cell = $crawler->filter('#audit-table td[data-audit-action="admin.user.suspended"]');
        self::assertCount(1, $cell);
        self::assertStringContainsString('LABEL-SUSPENDED', $cell->text());
        self::assertSame('admin.user.suspended', trim($cell->filter('code')->text()), 'le code brut reste disponible pour filtrer');
        $time = $crawler->filter('#audit-table tbody tr time')->first();
        self::assertNotNull($time->attr('datetime'));
        self::assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', trim($time->text()));

        // Evenement sans libelle (nouveau code) : le code seul, jamais le nom d'une cle de traduction.
        $crawler = $this->client->request('GET', '/fr/admin/audit?action=admin.user.future_event');
        $cell = $crawler->filter('#audit-table td[data-audit-action="admin.user.future_event"]');
        self::assertCount(1, $cell);
        self::assertSame('admin.user.future_event', trim($cell->text()));
        self::assertStringNotContainsString('audit.event.', (string) $this->client->getResponse()->getContent());
    }
}
