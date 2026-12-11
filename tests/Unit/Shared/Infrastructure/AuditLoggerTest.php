<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Domain\Audit\AuditLog;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

final class AuditLoggerTest extends TestCase
{
    public function testRedactsSecretsRecursively(): void
    {
        $clean = AuditLogger::redact([
            'role' => 'manager',
            'password' => 'hunter2',
            'plainToken' => 'abc',
            'nested' => ['totpSecret' => 'JBSW', 'email' => 'bob@example.test'],
            'object' => new \stdClass(),
        ]);

        self::assertSame([
            'role' => 'manager',
            'password' => AuditLogger::REDACTED,
            'plainToken' => AuditLogger::REDACTED,
            'nested' => ['totpSecret' => AuditLogger::REDACTED, 'email' => 'bob@example.test'],
            'object' => 'stdClass',
        ], $clean);
    }

    public function testPersistsWithoutFlushingSoItSharesTheActionTransaction(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(AuditLog::class));
        $em->expects(self::never())->method('flush');

        $stack = new RequestStack();
        $stack->push(Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.10']));
        $clock = new MockClock('2026-12-08 10:00:00');
        $actor = Uuid::v7();

        $entry = (new AuditLogger($em, $clock, $stack))->record('identity.member.removed', $actor, context: ['token' => 'x']);

        self::assertSame('identity.member.removed', $entry->getAction());
        self::assertSame($actor, $entry->getActorId());
        self::assertSame('192.0.2.10', $entry->getIpAddress());
        self::assertSame(['token' => AuditLogger::REDACTED], $entry->getContext());
        self::assertEquals($clock->now(), $entry->getOccurredAt());
    }

    public function testRejectsMalformedAction(): void
    {
        $logger = new AuditLogger($this->createStub(EntityManagerInterface::class), new MockClock(), new RequestStack());

        $this->expectException(\InvalidArgumentException::class);
        $logger->record('Delete everything; --');
    }
}
