<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Audit;

use App\Admin\Audit\Application\IpDisclosureAudit;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

/**
 * L3-k : afficher des adresses IP est journalise (admin.audit.consulted), une ligne par session et par fenetre.
 */
final class IpDisclosureAuditTest extends DatabaseTestCase
{
    public function testOneLinePerSessionAndWindow(): void
    {
        $clock = new MockClock('2026-12-13 10:00:00 UTC');
        $audit = new IpDisclosureAudit(self::getContainer()->get(AuditLogger::class), $this->em, $clock);
        $actor = Uuid::v7();
        $session = new Session(new MockArraySessionStorage());

        self::assertTrue($audit->recordDisplay($actor, $session, 50));
        self::assertFalse($audit->recordDisplay($actor, $session, 50), 'Meme session, meme fenetre : pas de seconde ligne.');
        $clock->sleep(IpDisclosureAudit::WINDOW_SECONDS - 1);
        self::assertFalse($audit->recordDisplay($actor, $session, 50));
        self::assertSame(1, $this->consulted($actor));

        $clock->sleep(1);
        self::assertTrue($audit->recordDisplay($actor, $session, 12), 'Fenetre ecoulee : nouvelle ligne.');
        self::assertSame(2, $this->consulted($actor));

        self::assertTrue($audit->recordDisplay($actor, new Session(new MockArraySessionStorage()), 3), 'Autre session : sa propre ligne.');
        self::assertSame(3, $this->consulted($actor));

        $row = $this->connection->fetchAssociative(
            "SELECT context::text AS context, subject_id FROM audit_log WHERE action = 'admin.audit.consulted' AND actor_id = :a ORDER BY id LIMIT 1",
            ['a' => $actor->toRfc4122()],
        );
        self::assertIsArray($row);
        self::assertSame($actor->toRfc4122(), $row['subject_id']);
        self::assertStringNotContainsString('203.0.113', (string) $row['context']);
    }

    private function consulted(Uuid $actor): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.audit.consulted' AND actor_id = :a", ['a' => $actor->toRfc4122()]);
    }
}
