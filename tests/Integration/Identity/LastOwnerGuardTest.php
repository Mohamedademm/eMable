<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Lot 2.0 : une organisation garde TOUJOURS au moins un owner, garanti par la base (trigger
 * membership_keep_one_owner), donc meme si le controle applicatif est contourne ou en course.
 */
final class LastOwnerGuardTest extends DatabaseTestCase
{
    public function testRemovingTheOnlyOwnerIsRefusedByTheDatabase(): void
    {
        [$organization, $owners] = $this->agencyWithOwners(1);
        $this->em->flush();

        $this->expectViolation(fn () => $this->connection->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $owners[0]]));

        self::assertSame(1, $this->owners($organization));
    }

    public function testDemotingTheOnlyOwnerIsRefusedByTheDatabase(): void
    {
        [$organization, $owners] = $this->agencyWithOwners(1);
        $this->em->flush();

        $this->expectViolation(fn () => $this->connection->executeStatement("UPDATE membership SET role = 'manager' WHERE id = :id", ['id' => $owners[0]]));

        self::assertSame(1, $this->owners($organization));
    }

    public function testMovingTheOnlyOwnerToAnotherOrganizationIsRefused(): void
    {
        [, $owners] = $this->agencyWithOwners(1);
        $other = $this->newOrganization('autre-agence');
        $this->em->flush();

        $this->expectViolation(fn () => $this->connection->executeStatement('UPDATE membership SET organization_id = :o WHERE id = :id', ['o' => $other->getId()->toRfc4122(), 'id' => $owners[0]]));
    }

    public function testRemovingOneOfTwoOwnersIsAllowedButNotTheSecond(): void
    {
        [$organization, $owners] = $this->agencyWithOwners(2);
        $this->em->flush();

        self::assertSame(1, $this->connection->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $owners[0]]));
        self::assertSame(1, $this->owners($organization));
        $this->expectViolation(fn () => $this->connection->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $owners[1]]));
    }

    public function testSwappingOwnersInOneStepIsAllowed(): void
    {
        [$organization, $owners] = $this->agencyWithOwners(1);
        $member = $this->newMembership($this->newUser('promoted'), $organization, OrganizationRole::Manager);
        $this->em->flush();

        // Promotion d'abord, retrait ensuite : jamais zero owner.
        $this->connection->executeStatement("UPDATE membership SET role = 'owner' WHERE id = :id", ['id' => $member->getId()->toRfc4122()]);
        $this->connection->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $owners[0]]);

        self::assertSame(1, $this->owners($organization));
    }

    public function testDeletingTheWholeOrganizationIsNotBlocked(): void
    {
        [$organization] = $this->agencyWithOwners(1);
        $this->em->flush();

        self::assertSame(1, $this->connection->executeStatement('DELETE FROM organization WHERE id = :id', ['id' => $organization->getId()->toRfc4122()]));
    }

    public function testViolationIsRecognisedThroughTheWrapperChain(): void
    {
        [, $owners] = $this->agencyWithOwners(1);
        $this->em->flush();

        $caught = null;
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('DELETE FROM membership WHERE id = :id', ['id' => $owners[0]]);
        } catch (\Throwable $e) {
            $caught = $e;
        } finally {
            $this->connection->rollBack();
        }

        self::assertNotNull($caught, 'Le trigger aurait du refuser.');
        self::assertTrue(MembershipRepository::isLastOwnerViolation(new \RuntimeException('wrapper', 0, $caught)));
        self::assertFalse(MembershipRepository::isLastOwnerViolation(new \RuntimeException('autre')));
    }

    /**
     * @return array{Organization, list<string>}
     */
    private function agencyWithOwners(int $count): array
    {
        $organization = $this->newOrganization('garde-fou-'.bin2hex(random_bytes(3)));
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->newMembership($this->newUser('owner'.$i.bin2hex(random_bytes(3))), $organization, OrganizationRole::Owner)->getId()->toRfc4122();
        }

        return [$organization, $ids];
    }

    private function owners(Organization $organization): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM membership WHERE organization_id = :o AND role = 'owner'", ['o' => $organization->getId()->toRfc4122()]);
    }

    private function expectViolation(callable $statement): void
    {
        // Point de sauvegarde : une erreur SQL abandonne sinon toute la transaction du test.
        $this->connection->beginTransaction();
        $violation = null;
        try {
            $statement();
        } catch (DriverException $e) {
            $violation = $e;
        } finally {
            $this->connection->rollBack();
        }

        self::assertNotNull($violation, 'La base aurait du refuser de laisser l\'agence sans owner.');
        self::assertSame('23514', $violation->getSQLState());
        self::assertTrue(MembershipRepository::isLastOwnerViolation($violation));
    }
}
