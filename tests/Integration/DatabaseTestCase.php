<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base des tests d'integration sur la base de TEST (emable_test, jamais la production) :
 * chaque test s'execute dans une transaction annulee a la fin => aucune donnee ne persiste.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;
    protected Connection $connection;
    protected \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;
        $this->connection = $em->getConnection();
        $this->connection->beginTransaction();
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00');
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    protected function newUser(string $local): User
    {
        $user = new User($local.'@example.test', $this->now);
        $this->em->persist($user);

        return $user;
    }

    protected function newOrganization(string $slug): Organization
    {
        $organization = new Organization('Agence '.$slug, $slug, $this->now);
        $this->em->persist($organization);

        return $organization;
    }

    protected function newMembership(User $user, Organization $organization, OrganizationRole $role): Membership
    {
        $membership = new Membership($user, $organization, $role, $this->now);
        $this->em->persist($membership);

        return $membership;
    }
}
