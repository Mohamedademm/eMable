<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Audit;

use App\Admin\Audit\Application\AuditCursor;
use App\Admin\Audit\Application\AuditFilter;
use App\Admin\Audit\Application\AuditReader;
use App\Shared\Domain\Audit\AuditLog;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L3-k : pagination par curseur (ordre total stable meme a date egale), filtres, IP seulement sur demande.
 */
final class AuditReaderTest extends DatabaseTestCase
{
    private const IP = '203.0.113.77';

    public function testCursorPaginationVisitsEveryRowOnceEvenWithIdenticalTimestamps(): void
    {
        $same = new \DateTimeImmutable('2026-12-01 10:00:00+00:00');
        $expected = [];
        for ($i = 0; $i < 7; ++$i) {
            // 5 lignes a la MEME seconde (colonne a la seconde), 2 lignes plus anciennes.
            $at = $i < 5 ? $same : $same->modify('-'.($i - 4).' hour');
            $expected[] = $this->insert('admin.pagination.row', $at)->getId()->toRfc4122();
        }
        $reader = new AuditReader($this->em);
        $filter = new AuditFilter(action: 'admin.pagination.');

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $reader->page($filter, $cursor, false, 3);
            foreach ($page->entries as $entry) {
                $seen[] = $entry->id;
            }
            $cursor = null === $page->nextCursor ? null : AuditCursor::decode($page->nextCursor);
            ++$pages;
        } while (null !== $cursor && $pages < 10);

        self::assertSame(3, $pages);
        self::assertCount(7, $seen);
        self::assertCount(7, array_unique($seen), 'Aucune ligne en double.');
        self::assertEqualsCanonicalizing($expected, $seen, 'Aucune ligne manquante.');
    }

    public function testIpAddressIsOnlyReturnedWhenRequested(): void
    {
        $this->insert('admin.ip.row', new \DateTimeImmutable('2026-12-01 10:00:00+00:00'));
        $reader = new AuditReader($this->em);
        $filter = new AuditFilter(action: 'admin.ip.row');

        self::assertNull($reader->page($filter, null, false)->entries[0]->ipAddress);
        self::assertSame(self::IP, $reader->page($filter, null, true)->entries[0]->ipAddress);
    }

    public function testFiltersAndLikeEscaping(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 10:00:00+00:00');
        $actor = Uuid::v7();
        $this->insert('identity.login.failed', $at, $actor);
        $this->insert('identity.login.succeeded', $at->modify('+1 minute'), $actor);
        $this->insert('identityXlogin.failed', $at);
        $this->insert('identity.mfa.access_refused', $at->modify('-3 day'));
        $reader = new AuditReader($this->em);

        $actions = static fn (AuditFilter $f): array => array_map(static fn ($e): string => $e->action, $reader->page($f, null, false)->entries);

        self::assertSame(['identity.login.succeeded', 'identity.login.failed'], $actions(new AuditFilter(actorId: $actor)));
        // « _ » n'est pas un joker : « identity_login » ne correspond pas a « identityXlogin ».
        self::assertSame([], $actions(new AuditFilter(action: 'identity_login')));
        self::assertSame(['identity.login.succeeded', 'identity.login.failed'], $actions(new AuditFilter(action: 'identity.login')));
        self::assertSame(['identity.login.failed'], $actions(new AuditFilter(actorId: $actor, outcome: AuditFilter::OUTCOME_FAILURE)));
        self::assertSame(['identity.login.succeeded'], $actions(new AuditFilter(actorId: $actor, outcome: AuditFilter::OUTCOME_SUCCESS)));
        self::assertSame(['identity.mfa.access_refused'], $actions(new AuditFilter(action: 'identity.mfa', outcome: AuditFilter::OUTCOME_FAILURE)));
        self::assertSame(
            ['identity.login.succeeded', 'identity.login.failed'],
            $actions(new AuditFilter(actorId: $actor, from: new \DateTimeImmutable('2026-12-01 00:00:00+00:00'), until: new \DateTimeImmutable('2026-12-02 00:00:00+00:00'))),
        );
        self::assertSame([], $actions(new AuditFilter(actorId: $actor, until: new \DateTimeImmutable('2026-12-01 10:00:00+00:00'))));
    }

    public function testThrottledActionsAreClassifiedAsFailures(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 10:00:00+00:00');
        $actor = Uuid::v7();
        $this->insert('shared.write.throttled', $at, $actor);
        $this->insert('shared.read.throttled', $at->modify('+1 minute'), $actor);
        $this->insert('property.listing.created', $at->modify('+2 minute'), $actor);
        $reader = new AuditReader($this->em);
        $actions = static fn (AuditFilter $f): array => array_map(static fn ($e): string => $e->action, $reader->page($f, null, false)->entries);

        self::assertSame(['shared.read.throttled', 'shared.write.throttled'], $actions(new AuditFilter(actorId: $actor, outcome: AuditFilter::OUTCOME_FAILURE)));
        self::assertSame(['property.listing.created'], $actions(new AuditFilter(actorId: $actor, outcome: AuditFilter::OUTCOME_SUCCESS)));
    }

    public function testMalformedCursorsAreRejected(): void
    {
        foreach (['', '!!!', 'e30', base64_encode('["x","y"]'), str_repeat('A', 300), rtrim(strtr(base64_encode('["2026-12-01T10:00:00+00:00","not-a-uuid"]'), '+/', '-_'), '=')] as $cursor) {
            self::assertNull(AuditCursor::decode($cursor), $cursor);
        }

        $cursor = new AuditCursor(new \DateTimeImmutable('2026-12-01 10:00:00+00:00'), Uuid::v7());
        $decoded = AuditCursor::decode($cursor->encode());
        self::assertNotNull($decoded);
        self::assertTrue($decoded->id->equals($cursor->id));
    }

    private function insert(string $action, \DateTimeImmutable $at, ?Uuid $actor = null): AuditLog
    {
        $entry = new AuditLog($action, $at, $actor ?? Uuid::v7(), null, 'test', 'x', ['marker' => 'reader-test'], self::IP);
        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }
}
