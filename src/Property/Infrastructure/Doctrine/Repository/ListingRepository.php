<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Doctrine\Repository;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Media\Domain\ListingMedia;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Lectures d'annonces. Deux familles :
 * - PUBLIQUES (availableQueryBuilder/findAvailable) : annonces "disponibles" seulement ;
 * - SCOPEES a un acteur (findOfIndividual, findOfOrganization) : "Mes annonces", via les memes portees que PropertyRepository ;
 * - moderation (findModerationQueue) : reservee a l'appelant qui a verifie listing.moderate (ListingModerationService).
 *
 * @extends ServiceEntityRepository<Listing>
 */
class ListingRepository extends ServiceEntityRepository
{
    public const UNIQUE_ACTIVE_INDEX = 'uniq_listing_active_per_operation';
    public const SCOPE_ALL = 'all';
    public const SCOPE_PERSONAL = 'me';

    public function __construct(
        ManagerRegistry $registry,
        private readonly PropertyRepository $properties,
        private readonly OrganizationFilterControl $filterControl,
    ) {
        parent::__construct($registry, Listing::class);
    }

    public function findOneByReference(string $reference): ?Listing
    {
        return $this->findOneBy(['reference' => $reference]);
    }

    /**
     * Requete des annonces "disponibles" (cahier §6) : statut publiee ET fin de publication non atteinte.
     * Vendues, louees, reservees, expirees, suspendues, brouillons... n'y figurent jamais.
     * Alias : l = Listing, p = Property.
     */
    public function availableQueryBuilder(\DateTimeImmutable $now): QueryBuilder
    {
        return $this->createQueryBuilder('l')
            ->join('l.property', 'p')
            ->andWhere('l.status = :available_status')
            ->andWhere('l.expiresAt IS NULL OR l.expiresAt > :available_now')
            ->setParameter('available_status', ListingStatus::Published->value)
            ->setParameter('available_now', $now);
    }

    /**
     * @return list<Listing>
     */
    public function findAvailable(\DateTimeImmutable $now, int $limit = 50): array
    {
        /** @var list<Listing> $result */
        $result = $this->availableQueryBuilder($now)
            ->orderBy('l.publishedAt', 'DESC')
            ->setMaxResults(max(1, min($limit, 200)))
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * "Mes annonces" d'un particulier (hors supprimees).
     *
     * @param list<ListingStatus>|null $statuses
     *
     * @return list<Listing>
     */
    public function findOfIndividual(User $user, ?array $statuses = null): array
    {
        $qb = $this->mine();
        $this->properties->scopeToIndividual($qb, $user);

        return $this->run($qb, $statuses);
    }

    /**
     * "Mes annonces" d'une agence pour un membre (liste vide si $viewer n'est pas membre).
     *
     * @param list<ListingStatus>|null $statuses
     *
     * @return list<Listing>
     */
    public function findOfOrganization(Organization $organization, User $viewer, ?array $statuses = null): array
    {
        return $this->filterControl->withoutFilter(function () use ($organization, $viewer, $statuses): array {
            $qb = $this->mine();
            $this->properties->scopeToOrganization($qb, $organization, $viewer);

            return $this->run($qb, $statuses);
        });
    }

    /**
     * "Mes annonces" paginees EN SQL (aucune annonce hors page n'est chargee), bien + type + ville + quartier + agence
     * charges par jointure (pas de N+1 a l'affichage). Portee : SCOPE_ALL (particulier + toutes ses agences),
     * SCOPE_PERSONAL (biens sans agence) ou une agence ; l'adhesion est reverifiee en SQL (EXISTS) pour chaque agence.
     * Tri : derniere modification, puis identifiant (ordre stable entre deux pages).
     *
     * @return list<Listing>
     */
    public function findMinePage(User $viewer, Organization|string $scope, ?ListingStatus $status, int $page, int $perPage): array
    {
        return $this->filterControl->withoutFilter(function () use ($viewer, $scope, $status, $page, $perPage): array {
            $qb = $this->mineScoped($viewer, $scope)
                ->addSelect('p', 't', 'c', 'd', 'o')
                ->join('p.type', 't')
                ->join('p.city', 'c')
                ->leftJoin('p.district', 'd')
                ->leftJoin('p.organization', 'o')
                ->orderBy('l.updatedAt', 'DESC')
                ->addOrderBy('l.id', 'DESC')
                ->setFirstResult(max(0, $page - 1) * $perPage)
                ->setMaxResults($perPage);
            if (null !== $status) {
                $qb->andWhere('l.status = :mine_status')->setParameter('mine_status', $status->value);
            }

            /** @var list<Listing> $result */
            $result = $qb->getQuery()->getResult();

            return $result;
        });
    }

    /**
     * Nombre d'annonces de "Mes annonces" par statut (hors supprimees), meme portee que findMinePage, une seule requete.
     *
     * @return array<string, int> valeur de ListingStatus => nombre
     */
    public function countMineByStatus(User $viewer, Organization|string $scope): array
    {
        return $this->filterControl->withoutFilter(function () use ($viewer, $scope): array {
            /** @var list<array{status: ListingStatus|string, total: int|string}> $rows */
            $rows = $this->mineScoped($viewer, $scope)
                ->select('l.status AS status', 'COUNT(l.id) AS total')
                ->resetDQLPart('orderBy')
                ->groupBy('l.status')
                ->getQuery()
                ->getArrayResult();

            $counts = [];
            foreach ($rows as $row) {
                $status = $row['status'];
                $counts[$status instanceof ListingStatus ? $status->value : (string) $status] = (int) $row['total'];
            }

            return $counts;
        });
    }

    /**
     * Photo principale de chaque annonce, en UNE requete.
     *
     * @param list<Listing> $listings
     *
     * @return array<string, ListingMedia> identifiant d'annonce (RFC 4122) => photo principale
     */
    public function findPrimaryMediaOf(array $listings): array
    {
        if ([] === $listings) {
            return [];
        }

        /** @var list<ListingMedia> $media */
        $media = $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(ListingMedia::class, 'm')
            ->andWhere('m.listing IN (:listings)')
            ->andWhere('m.primary = true')
            ->setParameter('listings', array_map(static fn (Listing $l): string => $l->getId()->toRfc4122(), $listings), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        $byListing = [];
        foreach ($media as $item) {
            $byListing[$item->getListing()->getId()->toRfc4122()] = $item;
        }

        return $byListing;
    }

    /**
     * File de moderation : annonces soumises ou en cours de controle, les plus anciennes d'abord.
     * Aucun controle d'acces ICI : passer par ListingModerationService.
     *
     * @return list<Listing>
     */
    public function findModerationQueue(int $limit = 100): array
    {
        /** @var list<Listing> $result */
        $result = $this->createQueryBuilder('l')
            ->andWhere('l.status IN (:queue)')
            ->setParameter('queue', [ListingStatus::Submitted->value, ListingStatus::InModeration->value])
            ->orderBy('l.submittedAt', 'ASC')
            ->setMaxResults(max(1, min($limit, 500)))
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Annonces publiees dont la fin de publication est atteinte (tache d'expiration).
     *
     * @return list<Listing>
     */
    public function findDueForExpiry(\DateTimeImmutable $now, int $limit = 200): array
    {
        /** @var list<Listing> $result */
        $result = $this->createQueryBuilder('l')
            ->andWhere('l.status = :published')
            ->andWhere('l.expiresAt IS NOT NULL AND l.expiresAt <= :now')
            ->setParameter('published', ListingStatus::Published->value)
            ->setParameter('now', $now)
            ->orderBy('l.expiresAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Doublons probables : autres annonces ACTIVES et deja SOUMISES (hors brouillons : sinon deux brouillons identiques
     * se bloqueraient mutuellement) de meme empreinte chez le meme proprietaire (et la meme agence).
     *
     * @return list<Listing>
     */
    public function findActiveDuplicatesOf(Listing $listing): array
    {
        $property = $listing->getProperty();
        $fingerprint = $listing->getDuplicateFingerprint();
        if (null === $fingerprint) {
            return [];
        }

        $qb = $this->createQueryBuilder('l')
            ->join('l.property', 'p')
            ->andWhere('l.duplicateFingerprint = :fingerprint')
            ->andWhere('l.id <> :self')
            ->andWhere('l.status IN (:active)')
            ->andWhere('p.owner = :owner')
            ->setParameter('fingerprint', $fingerprint)
            ->setParameter('self', $listing->getId(), UuidType::NAME)
            ->setParameter('active', array_map(static fn (ListingStatus $s): string => $s->value, array_filter(ListingStatus::activeSlot(), static fn (ListingStatus $s): bool => ListingStatus::Draft !== $s)))
            ->setParameter('owner', $property->getOwner()->getId(), UuidType::NAME);

        if (null === $property->getOrganization()) {
            $qb->andWhere('p.organization IS NULL');
        } else {
            $qb->andWhere('p.organization = :organization')
                ->setParameter('organization', $property->getOrganization()->getId(), UuidType::NAME);
        }

        /** @var list<Listing> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Vrai si l'exception vient de l'index unique "une annonce active par (bien, operation)".
     */
    public static function isActiveSlotViolation(\Throwable $error): bool
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof UniqueConstraintViolationException && str_contains($e->getMessage(), self::UNIQUE_ACTIVE_INDEX)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Annonces non supprimees d'un acteur dans une portee. A executer sous withoutFilter() : la portee est explicite.
     */
    private function mineScoped(User $viewer, Organization|string $scope): QueryBuilder
    {
        $qb = $this->createQueryBuilder('l')
            ->join('l.property', 'p')
            ->andWhere('l.status <> :deleted')
            ->setParameter('deleted', ListingStatus::Deleted->value)
            ->setParameter('scope_viewer', $viewer->getId(), UuidType::NAME);

        $personal = 'p.organization IS NULL AND p.owner = :scope_viewer';
        $member = \sprintf(
            'EXISTS (SELECT m.id FROM %s m WHERE m.user = :scope_viewer AND m.organization = p.organization)',
            Membership::class,
        );

        if ($scope instanceof Organization) {
            $qb->andWhere('p.organization = :scope_org')
                ->andWhere($member)
                ->setParameter('scope_org', $scope->getId(), UuidType::NAME);
        } elseif (self::SCOPE_PERSONAL === $scope) {
            $qb->andWhere($personal);
        } else {
            $qb->andWhere(\sprintf('((%s) OR (p.organization IS NOT NULL AND %s))', $personal, $member));
        }

        return $qb;
    }

    private function mine(): QueryBuilder
    {
        return $this->createQueryBuilder('l')
            ->addSelect('p')
            ->join('l.property', 'p')
            ->andWhere('l.status <> :deleted')
            ->setParameter('deleted', ListingStatus::Deleted->value)
            ->orderBy('l.updatedAt', 'DESC');
    }

    /**
     * @param list<ListingStatus>|null $statuses
     *
     * @return list<Listing>
     */
    private function run(QueryBuilder $qb, ?array $statuses): array
    {
        if (null !== $statuses && [] !== $statuses) {
            $qb->andWhere('l.status IN (:statuses)')
                ->setParameter('statuses', array_map(static fn (ListingStatus $s): string => $s->value, $statuses));
        }

        /** @var list<Listing> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }
}
