<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Doctrine\Repository;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Domain\Property;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Lectures de biens SCOPEES a un acteur (L2-b). Property n'est pas OrganizationOwned (voir Property) :
 * l'isolation repose sur ces requetes explicites + PropertyVoter. Aucune methode ne rend "tous les biens".
 *
 * @extends ServiceEntityRepository<Property>
 */
class PropertyRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly OrganizationFilterControl $filterControl,
    ) {
        parent::__construct($registry, Property::class);
    }

    /**
     * Biens d'un particulier : les siens ET sans agence (un bien confie a une agence n'est plus accessible
     * par l'ancien proprietaire nominal, voir Property).
     *
     * @return list<Property>
     */
    public function findOfIndividual(User $user): array
    {
        /** @var list<Property> $result */
        $result = $this->scopeToIndividual($this->createQueryBuilder('p'), $user)
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Biens d'une agence, a condition que $viewer en soit membre (sinon liste vide : echec ferme).
     *
     * @return list<Property>
     */
    public function findOfOrganization(Organization $organization, User $viewer): array
    {
        return $this->filterControl->withoutFilter(function () use ($organization, $viewer): array {
            /** @var list<Property> $result */
            $result = $this->scopeToOrganization($this->createQueryBuilder('p'), $organization, $viewer)
                ->orderBy('p.createdAt', 'DESC')
                ->getQuery()
                ->getResult();

            return $result;
        });
    }

    /**
     * Restreint une requete aux biens d'un particulier. $qb DOIT utiliser l'alias "p" pour Property.
     */
    public function scopeToIndividual(QueryBuilder $qb, User $user, string $alias = 'p'): QueryBuilder
    {
        return $qb
            ->andWhere($alias.'.organization IS NULL')
            ->andWhere($alias.'.owner = :scope_user')
            ->setParameter('scope_user', $user->getId(), UuidType::NAME);
    }

    /**
     * Restreint une requete aux biens d'une agence ou $viewer a une adhesion (EXISTS explicite, hors filtre
     * d'organisation : l'appelant execute la requete sous withoutFilter()).
     */
    public function scopeToOrganization(QueryBuilder $qb, Organization $organization, User $viewer, string $alias = 'p'): QueryBuilder
    {
        return $qb
            ->andWhere($alias.'.organization = :scope_org')
            ->andWhere(\sprintf(
                'EXISTS (SELECT m.id FROM %s m WHERE m.user = :scope_viewer AND m.organization = :scope_org)',
                Membership::class,
            ))
            ->setParameter('scope_org', $organization->getId(), UuidType::NAME)
            ->setParameter('scope_viewer', $viewer->getId(), UuidType::NAME);
    }
}
