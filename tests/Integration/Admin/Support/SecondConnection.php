<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Seconde connexion REELLE a la base de TEST pour prouver qu'un verrou est pris : la connexion du test (enveloppee dans
 * la transaction annulee de DatabaseTestCase) attend un verrou que la seconde detient, avec un delai court
 * (SQLSTATE 55P03). Les lignes validees par la seconde connexion sont supprimees dans tearDown(), APRES l'annulation de la
 * transaction du test (sinon sa cle etrangere / son verrou de ligne bloquerait la suppression).
 *
 * A utiliser dans une sous-classe de DatabaseTestCase (propriete `$connection`).
 */
trait SecondConnection
{
    private ?Connection $second = null;

    /** @var list<array{string, list<string>}> [table, identifiants] a supprimer en fin de test */
    private array $secondCleanup = [];

    private function secondConnection(): Connection
    {
        return $this->second ??= DriverManager::getConnection($this->connection->getParams());
    }

    /**
     * @param list<string> $ids
     */
    private function cleanSecondLater(string $table, array $ids): void
    {
        $this->secondCleanup[] = [$table, $ids];
    }

    private function releaseSecondConnection(): void
    {
        if (null === $this->second) {
            return;
        }
        while ($this->second->isTransactionActive()) {
            $this->second->rollBack();
        }
        // Ordre inverse de la creation (les references d'abord).
        foreach (array_reverse($this->secondCleanup) as [$table, $ids]) {
            foreach ($ids as $id) {
                $this->second->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $table), [$id]);
            }
        }
        $this->second->close();
        $this->second = null;
        $this->secondCleanup = [];
    }

    private function assertWaitsForTheLock(callable $attempt, string $message): void
    {
        $this->connection->executeStatement("SET LOCAL lock_timeout = '400ms'");
        try {
            $attempt();
        } catch (DriverException $timeout) {
            self::assertSame('55P03', $timeout->getSQLState(), $message.' (attendu : delai de verrou depasse, SQLSTATE 55P03)');

            return;
        }
        self::fail($message.' : l\'operation ne devait pas passer tant que l\'autre connexion detient le verrou.');
    }
}
