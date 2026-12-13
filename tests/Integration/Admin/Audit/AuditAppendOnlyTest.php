<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Audit;

use App\Shared\Domain\Audit\AuditLog;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Uid\Uuid;

/**
 * L3-k : le journal est append-only APPLIQUE PAR LA BASE (trigger PostgreSQL du Lot 1, tranche du plan : pas de role
 * applicatif distinct au Lot 3). Chaque tentative est faite en SQL direct ET en DQL, dans un point de sauvegarde (une
 * erreur PostgreSQL annule sinon toute la transaction du test).
 */
final class AuditAppendOnlyTest extends DatabaseTestCase
{
    public function testUpdateAndDeleteAreRejectedByTheDatabase(): void
    {
        $logger = self::getContainer()->get(AuditLogger::class);
        $entry = $logger->record('admin.test.recorded', Uuid::v7(), context: ['k' => 'original']);
        $this->em->flush();
        $id = $entry->getId()->toRfc4122();

        $attempts = [
            'UPDATE SQL' => fn () => $this->connection->executeStatement("UPDATE audit_log SET action = 'admin.test.tampered' WHERE id = :id", ['id' => $id]),
            'UPDATE du contexte' => fn () => $this->connection->executeStatement("UPDATE audit_log SET context = '{}'::jsonb WHERE id = :id", ['id' => $id]),
            'UPDATE de toutes les lignes' => fn () => $this->connection->executeStatement('UPDATE audit_log SET ip_address = NULL'),
            'DELETE SQL' => fn () => $this->connection->executeStatement('DELETE FROM audit_log WHERE id = :id', ['id' => $id]),
            'DELETE de toutes les lignes' => fn () => $this->connection->executeStatement('DELETE FROM audit_log'),
            'TRUNCATE' => fn () => $this->connection->executeStatement('TRUNCATE audit_log'),
            'UPDATE DQL' => fn () => $this->em->createQuery('UPDATE '.AuditLog::class." a SET a.action = 'admin.test.tampered' WHERE a.id = :id")->setParameter('id', $entry->getId(), 'uuid')->execute(),
            'DELETE DQL' => fn () => $this->em->createQuery('DELETE FROM '.AuditLog::class.' a WHERE a.id = :id')->setParameter('id', $entry->getId(), 'uuid')->execute(),
        ];

        foreach ($attempts as $label => $attempt) {
            $this->connection->executeStatement('SAVEPOINT audit_attempt');
            try {
                $attempt();
                self::fail($label.' : la base a ACCEPTE la modification du journal.');
            } catch (DriverException $exception) {
                self::assertStringContainsString('append-only', $exception->getMessage(), $label);
            } finally {
                $this->connection->executeStatement('ROLLBACK TO SAVEPOINT audit_attempt');
            }
        }

        $row = $this->connection->fetchAssociative('SELECT action, context FROM audit_log WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertSame('admin.test.recorded', $row['action']);
        self::assertSame(['k' => 'original'], json_decode((string) $row['context'], true, 4, \JSON_THROW_ON_ERROR));
    }

    public function testNoMigrationOrSchemaListenerWeakensTheTriggers(): void
    {
        $triggers = $this->connection->fetchFirstColumn(
            "SELECT tgname FROM pg_trigger WHERE tgrelid = 'audit_log'::regclass AND NOT tgisinternal AND tgenabled = 'O' ORDER BY tgname",
        );

        self::assertSame(['audit_log_no_truncate', 'audit_log_no_update_delete'], $triggers);
    }
}
