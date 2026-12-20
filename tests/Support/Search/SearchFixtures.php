<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Property\Domain\RentPeriod;
use App\Property\Media\Domain\ListingMedia;
use App\Shared\Domain\Money\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Annonces de test pour la recherche publique : creees par le domaine puis amenees a l'etat voulu par SQL (statut, dates de
 * publication et d'expiration), ce qui permet des cas que le cycle de vie nominal interdit (annonce "publiee" dont la date
 * d'expiration est passee, sans que la commande d'expiration ait tourne). Base de TEST uniquement, dans la transaction du test.
 */
final class SearchFixtures
{
    private static int $counter = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $connection,
        private readonly User $owner,
    ) {
    }

    /**
     * @param array{
     *   status?: string, operation?: Operation, type?: string, city?: string, district?: string|null, title?: string, description?: string,
     *   price?: int|null, rentPeriod?: RentPeriod, area?: int|null, land?: int|null, rooms?: int|null, bedrooms?: int|null, bathrooms?: int|null,
     *   newBuild?: bool, amenities?: list<string>, publishedDaysAgo?: int, expiresInDays?: int|null, lat?: string|null, lng?: string|null,
     *   hideAddress?: bool, addressLine?: string|null, contactName?: string|null, contactPhone?: string|null, contactEmail?: string|null,
     *   organization?: Organization|null, photos?: int
     * } $o
     */
    public function listing(array $o = []): Listing
    {
        $now = new \DateTimeImmutable();
        // Le gestionnaire est vide apres chaque annonce : on retrouve l'auteur par reference.
        $owner = $this->em->getReference(User::class, $this->owner->getId()) ?? throw new \LogicException('Owner fixture missing.');
        $operation = $o['operation'] ?? ('rented' === ($o['status'] ?? null) ? Operation::Rent : Operation::Sale);
        $city = $this->reference(City::class, $o['city'] ?? 'tunis-ville');
        $districtCode = \array_key_exists('district', $o) ? $o['district'] : null;
        $district = null === $districtCode ? null : $this->reference(District::class, $districtCode);
        $type = $this->reference(PropertyType::class, $o['type'] ?? 'apartment');

        $n = ++self::$counter;
        $property = new Property($owner, $o['organization'] ?? null, $type, $city, $district, \sprintf('EP-2026-%06d', 500_000 + $n), $now);
        $property->changeDetails(new PropertyDetails(
            livingArea: \array_key_exists('area', $o) ? $o['area'] : 90,
            landArea: $o['land'] ?? null,
            rooms: \array_key_exists('rooms', $o) ? $o['rooms'] : 3,
            bedrooms: \array_key_exists('bedrooms', $o) ? $o['bedrooms'] : 2,
            bathrooms: \array_key_exists('bathrooms', $o) ? $o['bathrooms'] : 1,
            newBuild: $o['newBuild'] ?? false,
        ), $now);
        if (isset($o['lat'], $o['lng'])) {
            $property->relocate($city, $district, $o['addressLine'] ?? null, $o['lat'], $o['lng'], $o['hideAddress'] ?? true, $now);
        } elseif (isset($o['addressLine'])) {
            $property->relocate($city, $district, $o['addressLine'], null, null, $o['hideAddress'] ?? true, $now);
        }
        if (isset($o['amenities'])) {
            $property->syncAmenities(array_map(fn (string $code): Amenity => $this->reference(Amenity::class, $code), $o['amenities']), $now);
        }
        $this->em->persist($property);

        $priceMillimes = \array_key_exists('price', $o) ? $o['price'] : 250_000_000;
        $price = null === $priceMillimes
            ? Price::onRequest()
            : (Operation::Rent === $operation ? Price::fixed(Money::of($priceMillimes, 'TND'), $o['rentPeriod'] ?? RentPeriod::Month) : Price::fixed(Money::of($priceMillimes, 'TND')));
        $listing = Listing::draft(
            $property,
            $operation,
            \sprintf('EM-2026-%06d', 700_000 + $n),
            $o['title'] ?? 'Bel appartement lumineux '.$n,
            $o['description'] ?? 'Appartement proche des commerces et des transports.',
            $price,
            $owner,
            $now,
        );
        $listing->changeContact($o['contactName'] ?? 'Contact Prive', $o['contactPhone'] ?? '+21620123456', $o['contactEmail'] ?? 'prive@example.test', $now);
        $this->em->persist($listing);
        for ($i = 0; $i < ($o['photos'] ?? 0); ++$i) {
            $this->em->persist(ListingMedia::create($listing, 'ab/'.bin2hex(random_bytes(16)), 'image/jpeg', 800, 600, 1000, $i, 0 === $i, 0 === $i ? 'Facade' : null, $now));
        }
        $this->em->flush();

        $status = $o['status'] ?? 'published';
        $publishedAgo = $o['publishedDaysAgo'] ?? 1;
        $expiresIn = \array_key_exists('expiresInDays', $o) ? $o['expiresInDays'] : 60;
        $hasStart = !\in_array($status, ['draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'deleted'], true);
        $published = $hasStart ? $now->modify(\sprintf('-%d days', $publishedAgo)) : null;
        $expires = $hasStart && null !== $expiresIn ? $now->modify(\sprintf('%+d days', $expiresIn)) : null;
        if (null !== $published && null !== $expires && $expires <= $published) {
            $published = $expires->modify('-1 day');
        }
        $this->connection->executeStatement(
            'UPDATE listing SET status = :status, published_at = :published, expires_at = :expires WHERE id = :id',
            ['status' => $status, 'published' => $published?->format('Y-m-d H:i:s'), 'expires' => $expires?->format('Y-m-d H:i:s'), 'id' => $listing->getId()->toRfc4122()],
        );
        $this->em->clear();

        return $listing;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function reference(string $class, string $code): object
    {
        $entity = $this->em->getRepository($class)->findOneBy(['code' => $code]);
        \assert(null !== $entity, \sprintf('Missing reference data %s "%s".', $class, $code));

        return $entity;
    }
}
