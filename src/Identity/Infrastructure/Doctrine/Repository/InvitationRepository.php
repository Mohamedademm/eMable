<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Doctrine\Repository;

use App\Identity\Domain\Invitation;
use App\Identity\Domain\Organization;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<Invitation>
 */
class InvitationRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly OrganizationFilterControl $filterControl,
    ) {
        parent::__construct($registry, Invitation::class);
    }

    /**
     * Hors filtre : la possession du jeton (256 bits) EST l'autorisation de lecture ;
     * l'invite n'a pas encore d'adhesion dans l'organisation. Recherche par empreinte.
     */
    public function findOneByToken(string $token): ?Invitation
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        return $this->filterControl->withoutFilter(
            fn (): ?Invitation => $this->findOneBy(['tokenHash' => Invitation::hashToken($token)]),
        );
    }

    /**
     * Invitations en attente d'une organisation (SOUMIS au filtre d'organisation).
     *
     * @return list<Invitation>
     */
    public function findPendingForOrganization(Organization $organization, \DateTimeImmutable $now): array
    {
        /** @var list<Invitation> $result */
        $result = $this->createQueryBuilder('i')
            ->andWhere('i.organization = :organization')
            ->andWhere('i.acceptedAt IS NULL')
            ->andWhere('i.revokedAt IS NULL')
            ->andWhere('i.expiresAt > :now')
            ->setParameter('organization', $organization->getId(), UuidType::NAME)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy('i.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $result;
    }
}
