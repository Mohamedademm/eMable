<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Referentials;

use App\Admin\Referentials\Application\DelegationImportService;
use App\Admin\Referentials\Domain\ImportBatch;
use App\Identity\Domain\User;
use App\Tests\Integration\Admin\Support\SecondConnection;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L3-h : verrous de l'import prouves avec DEUX connexions reelles a la base de TEST. La seconde detient le verrou, la
 * connexion du test (service reel) doit ATTENDRE puis echouer au delai (55P03) ; sans verrou dans le service, l'appel passerait.
 * Les lignes validees par la seconde connexion (adresses @example.test) sont supprimees en fin de test.
 */
final class DelegationImportLocksTest extends DatabaseTestCase
{
    use SecondConnection;

    private const CSV = "region_code,city_code,name_fr,name_ar,name_en\nTN-11,test-lock-a,A,A,A\n";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        parent::tearDown(); // annule d'abord la transaction du test (libere ses verrous de ligne)
        $this->releaseSecondConnection();
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testPreviewQuotaCheckWaitsForTheUsersAdvisoryLock(): void
    {
        $second = $this->secondConnection();
        $userId = Uuid::v7()->toRfc4122();
        $second->executeStatement(
            "INSERT INTO app_user (id, email, roles, backup_code_hashes, created_at) VALUES (?, ?, '[]', '[]', now())",
            [$userId, 'lock.quota.'.substr($userId, -12).'@example.test'],
        );
        $this->cleanSecondLater('app_user', [$userId]);
        $locked = $this->em->find(User::class, $userId);
        self::assertInstanceOf(User::class, $locked);
        $free = $this->newUser('lock-free');
        $this->em->flush();

        // Une AUTRE transaction detient le verrou de quota de $locked (envoi en cours : verification + insertion non terminees).
        $second->beginTransaction();
        $second->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [DelegationImportService::quotaLockKey($locked)]);

        $service = self::getContainer()->get(DelegationImportService::class);

        // Temoin : un autre utilisateur n'est pas gene (le verrou est PAR utilisateur).
        $batch = $service->preview($free, 'free.csv', $this->tempFile(self::CSV));
        self::assertSame('previewed', $batch->getStatus()->value);

        // Le meme utilisateur attend : sa verification du quota est serialisee avec l'envoi concurrent.
        $this->assertWaitsForTheLock(
            fn () => $service->preview($locked, 'locked.csv', $this->tempFile(self::CSV)),
            'Le quota d\'un utilisateur doit etre verifie sous verrou',
        );
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM import_batch WHERE uploaded_by_id = ?', [$userId]), 'Aucun lot insere sans le verrou.');
    }

    public function testApplyWaitsForTheRowLockOfTheBatch(): void
    {
        $second = $this->secondConnection();
        $batchId = Uuid::v7()->toRfc4122();
        $second->executeStatement(
            "INSERT INTO import_batch (id, status, payload, total_rows, new_rows, updated_rows, unchanged_rows, error_count, kind, file_name, file_hash, created_at) VALUES (?, 'previewed', ?, 1, 1, 0, 0, 0, 'delegations', 'locks.csv', ?, now())",
            [$batchId, self::CSV, hash('sha256', self::CSV)],
        );
        $this->cleanSecondLater('import_batch', [$batchId]);
        $batch = $this->em->find(ImportBatch::class, $batchId);
        self::assertInstanceOf(ImportBatch::class, $batch);
        $admin = $this->newUser('lock-apply-admin');
        $admin->grantPlatformRole('ROLE_ADMIN');
        $this->em->flush();

        // Une autre confirmation tient deja la ligne du lot (SELECT ... FOR KEY SHARE : bloque un FOR UPDATE mais pas un UPDATE ordinaire, pour que la preuve porte sur le verrou du service lui-meme).
        $second->beginTransaction();
        $second->fetchOne('SELECT id FROM import_batch WHERE id = ? FOR KEY SHARE', [$batchId]);

        $service = self::getContainer()->get(DelegationImportService::class);
        $this->assertWaitsForTheLock(
            fn () => $service->apply($admin, $batch),
            'La confirmation doit verrouiller la ligne du lot (PESSIMISTIC_WRITE)',
        );
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code = 'test-lock-a'"));
        $second->rollBack();
        self::assertSame('previewed', $second->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$batchId]));
    }

    public function testCancelDoesNotOverwriteABatchConfirmedInTheMeantime(): void
    {
        $service = self::getContainer()->get(DelegationImportService::class);
        $actor = $this->newUser('cancel-stale');
        $this->em->flush();
        $batch = $service->preview($actor, 'stale.csv', $this->tempFile(self::CSV));
        // Une confirmation concurrente passe le lot a "applied" en base ; $batch (en memoire) le croit encore "previewed".
        $this->em->getConnection()->executeStatement("UPDATE import_batch SET status = 'applied', payload = NULL, applied_at = now() WHERE id = ?", [$batch->getId()->toRfc4122()]);

        try {
            $service->cancel($actor, $batch);
            self::fail('Annuler un lot deja confirme doit etre refuse.');
        } catch (\App\Admin\Referentials\Application\ImportFailure) {
        }

        self::assertSame('applied', $this->em->getConnection()->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$batch->getId()->toRfc4122()]));
    }

    private function tempFile(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'emable-lock-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
