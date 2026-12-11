<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Lot 2.0 : course REELLE entre deux transactions (deux connexions distinctes, donnees validees en base) :
 * deux owners se retirent "en meme temps". Sans verrou, chacun voit l'autre owner encore present et les deux
 * passent (agence sans owner). Avec le verrou de ligne sur l'organisation, la seconde transaction ATTEND la
 * premiere, puis recompte et echoue.
 */
final class LastOwnerConcurrencyTest extends KernelTestCase
{
    private Connection $setup;
    private Connection $a;
    private Connection $b;
    private string $organizationId = '';

    /** @var list<string> */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var array<string, mixed> $params */
        $params = $em->getConnection()->getParams();
        // Trois connexions independantes (donnees validees visibles de chacune), distinctes de celle du noyau.
        $this->setup = DriverManager::getConnection($params);
        $this->a = DriverManager::getConnection($params);
        $this->b = DriverManager::getConnection($params);
    }

    protected function tearDown(): void
    {
        foreach ([$this->a, $this->b] as $connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        // Nettoyage des donnees validees (l'agence d'abord : sa suppression en cascade n'est pas bloquee).
        if ('' !== $this->organizationId) {
            $this->setup->executeStatement('DELETE FROM organization WHERE id = :id', ['id' => $this->organizationId]);
        }
        foreach ($this->userIds as $id) {
            $this->setup->executeStatement('DELETE FROM app_user WHERE id = :id', ['id' => $id]);
        }
        foreach ([$this->setup, $this->a, $this->b] as $connection) {
            $connection->close();
        }
        parent::tearDown();
    }

    public function testSecondConcurrentOwnerRemovalWaitsThenFails(): void
    {
        [$first, $second] = $this->seedAgencyWithTwoOwners();

        $this->a->beginTransaction();
        self::assertSame(1, $this->a->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $first]));

        // B retire l'autre owner PENDANT que A n'a pas termine : il doit etre mis en attente (verrou).
        $this->b->beginTransaction();
        $this->b->executeStatement("SET LOCAL lock_timeout = '400ms'");
        $waited = null;
        try {
            $this->b->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $second]);
        } catch (DriverException $e) {
            $waited = $e;
        }
        $this->b->rollBack();
        self::assertNotNull($waited, 'B n\'a pas ete serialise derriere A : deux owners ont pu se retirer en parallele.');
        self::assertSame('55P03', $waited->getSQLState(), 'B doit attendre le verrou de l\'organisation (lock_not_available).');

        // A valide ; B rejoue : il voit maintenant zero autre owner et est refuse.
        $this->a->commit();
        $this->b->beginTransaction();
        $refused = null;
        try {
            $this->b->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $second]);
        } catch (DriverException $e) {
            $refused = $e;
        }
        $this->b->rollBack();
        self::assertNotNull($refused, 'L\'agence est restee sans owner.');
        self::assertSame('23514', $refused->getSQLState());

        self::assertSame(1, (int) $this->setup->fetchOne("SELECT COUNT(*) FROM membership WHERE organization_id = :o AND role = 'owner'", ['o' => $this->organizationId]));
    }

    /**
     * @return array{string, string} identifiants des deux adhesions owner
     */
    private function seedAgencyWithTwoOwners(): array
    {
        $this->organizationId = Uuid::v7()->toRfc4122();
        $suffix = bin2hex(random_bytes(4));
        $this->setup->executeStatement(
            'INSERT INTO organization (id, name, slug, created_at) VALUES (:id, :name, :slug, now())',
            ['id' => $this->organizationId, 'name' => 'Course '.$suffix, 'slug' => 'course-'.$suffix],
        );

        $memberships = [];
        foreach ([0, 1] as $i) {
            $userId = Uuid::v7()->toRfc4122();
            $this->userIds[] = $userId;
            $this->setup->executeStatement(
                "INSERT INTO app_user (id, email, roles, backup_code_hashes, created_at) VALUES (:id, :email, '[]', '[]', now())",
                ['id' => $userId, 'email' => 'race'.$i.'.'.$suffix.'@example.test'],
            );
            $membershipId = Uuid::v7()->toRfc4122();
            $this->setup->executeStatement(
                "INSERT INTO membership (id, joined_at, role, user_id, organization_id) VALUES (:id, now(), 'owner', :u, :o)",
                ['id' => $membershipId, 'u' => $userId, 'o' => $this->organizationId],
            );
            $memberships[] = $membershipId;
        }

        return [$memberships[0], $memberships[1]];
    }
}
