<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

/**
 * Deux agences A et B ; un depot d'adhesions en memoire (stub) qui repond
 * exactement comme MembershipRepository (recherche par utilisateur + organisation).
 */
abstract class VoterTestCase extends TestCase
{
    protected \DateTimeImmutable $now;
    protected Organization $agencyA;
    protected Organization $agencyB;

    /** @var list<Membership> */
    private array $memberships = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00');
        $this->agencyA = new Organization('Agence A', 'agence-a', $this->now);
        $this->agencyB = new Organization('Agence B', 'agence-b', $this->now);
        $this->memberships = [];
    }

    protected function user(string $local, string ...$platformRoles): User
    {
        $user = new User($local.'@example.test', $this->now);
        foreach ($platformRoles as $role) {
            $user->grantPlatformRole($role);
        }

        return $user;
    }

    protected function member(User $user, Organization $organization, OrganizationRole $role): Membership
    {
        $membership = new Membership($user, $organization, $role, $this->now);
        $this->memberships[] = $membership;

        return $membership;
    }

    protected function repository(): MembershipRepository
    {
        $repository = $this->createStub(MembershipRepository::class);
        $repository->method('findOneForUserAndOrganization')->willReturnCallback(
            function (Uuid $userId, Uuid $organizationId): ?Membership {
                foreach ($this->memberships as $m) {
                    if ($m->getUser()->getId()->equals($userId) && $m->getOrganizationId()->equals($organizationId)) {
                        return $m;
                    }
                }

                return null;
            },
        );
        $repository->method('countOwners')->willReturnCallback(
            fn (Uuid $organizationId): int => \count(array_filter(
                $this->memberships,
                static fn (Membership $m): bool => $m->isOwner() && $m->getOrganizationId()->equals($organizationId),
            )),
        );

        return $repository;
    }

    protected function token(?User $user): TokenInterface
    {
        return null === $user ? new NullToken() : new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
