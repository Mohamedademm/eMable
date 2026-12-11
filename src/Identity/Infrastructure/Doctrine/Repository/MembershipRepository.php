<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Doctrine\Repository;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Les methodes marquees "hors filtre" servent l'autorisation elle-meme
 * (adhesions de l'utilisateur courant, decompte des owners) : elles ne doivent pas
 * dependre de l'organisation active.
 *
 * @extends ServiceEntityRepository<Membership>
 */
class MembershipRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly OrganizationFilterControl $filterControl,
    ) {
        parent::__construct($registry, Membership::class);
    }

    /**
     * Hors filtre : base des Voters et de la verification de l'organisation active.
     */
    public function findOneForUserAndOrganization(Uuid $userId, Uuid $organizationId): ?Membership
    {
        return $this->filterControl->withoutFilter(function () use ($userId, $organizationId): ?Membership {
            /** @var Membership|null $membership */
            $membership = $this->createQueryBuilder('m')
                ->andWhere('IDENTITY(m.user) = :user')
                ->andWhere('IDENTITY(m.organization) = :organization')
                ->setParameter('user', $userId, UuidType::NAME)
                ->setParameter('organization', $organizationId, UuidType::NAME)
                ->getQuery()
                ->getOneOrNullResult();

            return $membership;
        });
    }

    /**
     * Hors filtre : toutes les adhesions de l'utilisateur (selecteur d'organisation active).
     *
     * @return list<Membership>
     */
    public function findAllForUser(User $user): array
    {
        return $this->filterControl->withoutFilter(function () use ($user): array {
            /** @var list<Membership> $result */
            $result = $this->createQueryBuilder('m')
                ->addSelect('o')
                ->join('m.organization', 'o')
                ->andWhere('m.user = :user')
                ->setParameter('user', $user->getId(), UuidType::NAME)
                ->orderBy('o.name', 'ASC')
                ->getQuery()
                ->getResult();

            return $result;
        });
    }

    /**
     * Membres d'une organisation (SOUMIS au filtre d'organisation).
     *
     * @return list<Membership>
     */
    public function findByOrganization(Organization $organization): array
    {
        /** @var list<Membership> $result */
        $result = $this->createQueryBuilder('m')
            ->addSelect('u')
            ->join('m.user', 'u')
            ->andWhere('m.organization = :organization')
            ->setParameter('organization', $organization->getId(), UuidType::NAME)
            ->orderBy('m.joinedAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Vrai si l'erreur vient du garde-fou PostgreSQL "une organisation garde au moins un owner"
     * (trigger membership_keep_one_owner, SQLSTATE 23514) : course entre deux retraits d'owners.
     */
    public static function isLastOwnerViolation(\Throwable $error): bool
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof DriverException && '23514' === $e->getSQLState()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hors filtre : regle "au moins un owner" (decompte exact quel que soit le contexte).
     */
    public function countOwners(Uuid $organizationId): int
    {
        return $this->filterControl->withoutFilter(function () use ($organizationId): int {
            $count = $this->createQueryBuilder('m')
                ->select('COUNT(m.id)')
                ->andWhere('IDENTITY(m.organization) = :organization')
                ->andWhere('m.role = :role')
                ->setParameter('organization', $organizationId, UuidType::NAME)
                ->setParameter('role', OrganizationRole::Owner->value)
                ->getQuery()
                ->getSingleScalarResult();

            return (int) $count;
        });
    }
}
