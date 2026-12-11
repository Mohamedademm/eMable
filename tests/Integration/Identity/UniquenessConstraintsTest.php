<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Membership;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class UniquenessConstraintsTest extends DatabaseTestCase
{
    public function testMembershipIsUniquePerUserAndOrganization(): void
    {
        $user = $this->newUser('alice');
        $agency = $this->newOrganization('agence-unique');
        $this->newMembership($user, $agency, OrganizationRole::Agent);
        $this->em->flush();

        $this->em->persist(new Membership($user, $agency, OrganizationRole::Manager, $this->now));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testSameUserMayJoinTwoOrganizations(): void
    {
        $user = $this->newUser('alice');
        $this->newMembership($user, $this->newOrganization('agence-un'), OrganizationRole::Agent);
        $this->newMembership($user, $this->newOrganization('agence-deux'), OrganizationRole::Owner);
        $this->em->flush();

        $this->addToAssertionCount(1);
    }

    public function testEmailIsUniqueRegardlessOfCase(): void
    {
        $this->newUser('alice');
        $this->em->flush();

        $this->em->persist(new User('ALICE@Example.Test', $this->now));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testLookupByEmailIsCaseInsensitive(): void
    {
        $alice = $this->newUser('alice');
        $this->em->flush();

        $users = self::getContainer()->get(UserRepository::class);

        self::assertSame($alice, $users->findOneByEmail('  Alice@EXAMPLE.test'));
        self::assertNull($users->findOneByEmail('not an email'));
    }
}
