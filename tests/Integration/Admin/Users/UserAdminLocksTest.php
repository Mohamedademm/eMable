<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Users;

use App\Admin\Users\Application\UserAdminService;
use App\Identity\Domain\User;
use App\Tests\Integration\Admin\Support\SecondConnection;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * L3-g : la verification « il reste un autre SUPER_ADMIN actif » se fait SOUS VERROU de toutes les lignes super-admin
 * (SELECT ... FOR UPDATE), prouve avec DEUX connexions reelles : une seconde transaction detient ces lignes, la
 * suspension doit attendre (delai de verrou, SQLSTATE 55P03) et ne rien ecrire. Les comptes @example.test valides par la
 * seconde connexion sont supprimes en fin de test.
 */
final class UserAdminLocksTest extends DatabaseTestCase
{
    use SecondConnection;

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->releaseSecondConnection();
    }

    public function testSuspendingASuperAdminWaitsForTheSuperAdminRowLocks(): void
    {
        $second = $this->secondConnection();
        $ids = [Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()];
        foreach ($ids as $i => $id) {
            $second->executeStatement(
                "INSERT INTO app_user (id, email, roles, verified_at, backup_code_hashes, created_at) VALUES (?, ?, '[\"ROLE_SUPER_ADMIN\"]', now(), '[]', now())",
                [$id, 'lock.super.'.$i.'.'.substr($id, -12).'@example.test'],
            );
        }
        $this->cleanSecondLater('app_user', $ids);
        $actor = $this->em->find(User::class, $ids[0]);
        $target = $this->em->find(User::class, $ids[1]);
        self::assertInstanceOf(User::class, $actor);
        self::assertInstanceOf(User::class, $target);

        // Une AUTRE transaction (retrogradation ou suspension concurrente d'un super-admin) tient deja ces lignes (FOR KEY SHARE : bloque un FOR UPDATE, pas un UPDATE ordinaire ; la preuve porte donc sur le verrou lui-meme).
        $second->beginTransaction();
        $second->fetchAllAssociative("SELECT id FROM app_user WHERE roles::jsonb @> '[\"ROLE_SUPER_ADMIN\"]'::jsonb ORDER BY id FOR KEY SHARE");

        $service = self::getContainer()->get(UserAdminService::class);
        $this->assertWaitsForTheLock(
            fn () => $service->suspend($actor, $target, 'test'),
            'La suspension d\'un super-administrateur doit attendre le verrou des lignes super-admin',
        );
        self::assertNull($second->fetchOne('SELECT suspended_at FROM app_user WHERE id = ?', [$ids[1]]), 'Rien n\'est ecrit.');
    }
}
