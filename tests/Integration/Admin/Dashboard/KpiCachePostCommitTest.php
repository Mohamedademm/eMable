<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Dashboard;

use App\Admin\Dashboard\Application\DashboardKpis;
use App\Identity\Domain\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * L3-c : le cache des indicateurs n'est vide qu'APRES le commit reel de la transaction qui ecrit, jamais au flush.
 *
 * Ce test n'utilise PAS l'enveloppe transactionnelle de DatabaseTestCase (qui n'est jamais validee) : il valide
 * REELLEMENT une ligne de la base de TEST (adresse @example.test) puis la supprime en fin de test.
 */
final class KpiCachePostCommitTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;
    private CacheInterface $cache;

    /** @var list<string> */
    private array $createdUserIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->cache = self::getContainer()->get(CacheInterface::class);
        self::assertSame(0, $this->connection->getTransactionNestingLevel(), 'Ce test ne doit pas etre enveloppe dans une transaction.');
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        foreach ($this->createdUserIds as $id) {
            $this->connection->executeStatement('DELETE FROM app_user WHERE id = ?', [$id]);
        }
        $this->cache->delete(DashboardKpis::CACHE_KEY);
        parent::tearDown();
    }

    public function testTheCacheIsEmptiedAfterTheRealCommitAndNotAtFlushTime(): void
    {
        $this->seedCache();

        $this->connection->beginTransaction();
        $this->em->persist($this->newUser('kpi.postcommit.a'));
        $this->em->flush();

        // Le flush est fait, la transaction exterieure ne l'est pas : une lecture concurrente ne doit pas voir l'etat « frais »
        // ni remettre en cache l'ancien. Le cache n'est donc PAS encore vide.
        self::assertSame('seed', $this->cacheValue(), 'Cache vide trop tot : avant le commit reel.');

        $this->connection->commit();

        self::assertSame('recomputed', $this->cacheValue(), 'Le cache doit etre vide apres le commit reel.');
    }

    public function testARolledBackWriteLeavesTheCacheUntouched(): void
    {
        $this->seedCache();

        $this->connection->beginTransaction();
        $this->em->persist($this->newUser('kpi.postcommit.b'));
        $this->em->flush();
        $this->connection->rollBack();

        self::assertSame('seed', $this->cacheValue(), 'Rien n\'a ete ecrit : le cache reste valable.');

        // Et l'intention annulee ne fuit pas dans la transaction suivante (sans effet sur les indicateurs).
        $this->connection->beginTransaction();
        $this->connection->executeStatement('SELECT 1');
        $this->connection->commit();
        self::assertSame('seed', $this->cacheValue());
    }

    public function testAFlushOutsideAnyTransactionStillEmptiesTheCache(): void
    {
        $this->seedCache();

        $this->em->persist($this->newUser('kpi.postcommit.c'));
        $this->em->flush();

        self::assertSame('recomputed', $this->cacheValue());
    }

    private function seedCache(): void
    {
        $this->cache->delete(DashboardKpis::CACHE_KEY);
        $this->cache->get(DashboardKpis::CACHE_KEY, static fn (): string => 'seed');
        self::assertSame('seed', $this->cacheValue());
    }

    private function cacheValue(): string
    {
        return $this->cache->get(DashboardKpis::CACHE_KEY, static fn (): string => 'recomputed');
    }

    private function newUser(string $local): User
    {
        $user = new User($local.'@example.test', new \DateTimeImmutable());
        $this->createdUserIds[] = $user->getId()->toRfc4122();

        return $user;
    }
}
