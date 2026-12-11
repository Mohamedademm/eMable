<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Domain\Audit\AuditLog;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Uid\Uuid;

/**
 * L1-c : la table audit_log est append-only, garantie par trigger PostgreSQL
 * (meme un acces SQL direct, hors ORM, est refuse).
 */
final class AuditLogImmutabilityTest extends DatabaseTestCase
{
    private Uuid $entryId;

    protected function setUp(): void
    {
        parent::setUp();
        $logger = self::getContainer()->get(AuditLogger::class);
        $entry = $logger->record('identity.test.recorded', Uuid::v7(), context: ['k' => 'v']);
        $this->em->flush();
        $this->entryId = $entry->getId();
    }

    public function testInsertIsAllowedAndReadable(): void
    {
        $this->em->clear();
        $found = $this->em->find(AuditLog::class, $this->entryId);

        self::assertInstanceOf(AuditLog::class, $found);
        self::assertSame('identity.test.recorded', $found->getAction());
        self::assertSame(['k' => 'v'], $found->getContext());
    }

    public function testUpdateIsRefusedByPostgres(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/audit_log is append-only: UPDATE refused/');

        $this->connection->executeStatement(
            'UPDATE audit_log SET action = :a WHERE id = :id',
            ['a' => 'identity.test.tampered', 'id' => $this->entryId->toRfc4122()],
        );
    }

    public function testDeleteIsRefusedByPostgres(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/audit_log is append-only: DELETE refused/');

        $this->connection->executeStatement('DELETE FROM audit_log WHERE id = :id', ['id' => $this->entryId->toRfc4122()]);
    }

    public function testTruncateIsRefusedByPostgres(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/audit_log is append-only: TRUNCATE refused/');

        $this->connection->executeStatement('TRUNCATE audit_log');
    }
}
