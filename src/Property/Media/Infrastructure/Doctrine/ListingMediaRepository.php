<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Doctrine;

use App\Property\Domain\Listing;
use App\Property\Media\Domain\ListingMedia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Acces aux photos. AUCUNE methode ne controle l'acces : l'autorisation (Voter) est faite par
 * MediaService et MediaController avant tout usage.
 *
 * @extends ServiceEntityRepository<ListingMedia>
 */
class ListingMediaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ListingMedia::class);
    }

    /**
     * Photos d'une annonce dans l'ordre d'affichage. $fresh recharge les lignes depuis la base
     * (a utiliser APRES avoir pris le verrou de l'annonce : une autre requete a pu les changer).
     *
     * @return list<ListingMedia>
     */
    public function findOrdered(Listing $listing, bool $fresh = false): array
    {
        $query = $this->createQueryBuilder('m')
            ->andWhere('m.listing = :listing')
            ->setParameter('listing', $listing->getId(), 'uuid')
            ->orderBy('m.position', 'ASC')
            ->addOrderBy('m.createdAt', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery();
        if ($fresh) {
            $query->setHint(Query::HINT_REFRESH, true);
        }

        /** @var list<ListingMedia> $media */
        $media = $query->getResult();

        return $media;
    }

    public function countFor(Listing $listing): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.listing = :listing')
            ->setParameter('listing', $listing->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findOneByIdString(string $id): ?ListingMedia
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->find(Uuid::fromString($id));
    }

    /**
     * Photo principale d'une annonce (null si aucune photo).
     */
    public function findPrimary(Listing $listing): ?ListingMedia
    {
        return $this->findOneBy(['listing' => $listing, 'primary' => true]);
    }
}
