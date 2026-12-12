<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\PropertyType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Referentiels proposes par l'assistant (types, villes, quartiers, equipements), tries dans la langue de la requete.
 * Seuls les elements ACTIFS sont proposes ; la valeur envoyee est toujours le code stable (jamais un identifiant libre).
 */
final class ReferenceChoices
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function locale(): string
    {
        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'fr';

        return \in_array($locale, ['fr', 'ar', 'en'], true) ? $locale : 'fr';
    }

    /**
     * @return list<PropertyType>
     */
    public function types(): array
    {
        /** @var list<PropertyType> $types */
        $types = $this->entityManager->getRepository(PropertyType::class)->findBy(['active' => true], ['sortOrder' => 'ASC', 'code' => 'ASC']);

        return $types;
    }

    public function typeByCode(string $code): ?PropertyType
    {
        $type = $this->entityManager->getRepository(PropertyType::class)->findOneBy(['code' => $code, 'active' => true]);

        return $type instanceof PropertyType ? $type : null;
    }

    /**
     * @return list<City>
     */
    public function cities(): array
    {
        /** @var list<City> $cities */
        $cities = $this->entityManager->getRepository(City::class)->findAll();
        $locale = $this->locale();
        $collator = new \Collator($locale);
        usort($cities, static fn (City $a, City $b): int => (int) $collator->compare($a->getRegion()->getName()->for($locale), $b->getRegion()->getName()->for($locale))
            ?: (int) $collator->compare($a->getName()->for($locale), $b->getName()->for($locale)));

        return $cities;
    }

    /**
     * @return list<District>
     */
    public function districts(): array
    {
        /** @var list<District> $districts */
        $districts = $this->entityManager->getRepository(District::class)->findAll();
        $locale = $this->locale();
        $collator = new \Collator($locale);
        usort($districts, static fn (District $a, District $b): int => (int) $collator->compare($a->getCity()->getName()->for($locale), $b->getCity()->getName()->for($locale))
            ?: (int) $collator->compare($a->getName()->for($locale), $b->getName()->for($locale)));

        return $districts;
    }

    /**
     * @return list<Amenity>
     */
    public function amenities(): array
    {
        /** @var list<Amenity> $amenities */
        $amenities = $this->entityManager->getRepository(Amenity::class)->findBy(['active' => true], ['sortOrder' => 'ASC', 'code' => 'ASC']);

        return $amenities;
    }
}
