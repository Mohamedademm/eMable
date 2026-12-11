<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Domain\City;
use App\Property\Domain\Country;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Domain\PropertyCategory;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Property\Domain\Region;
use App\Property\Domain\RentPeriod;
use App\Shared\Domain\I18n\TranslatedName;
use App\Shared\Domain\Money\Money;

/**
 * Objets du catalogue construits en memoire (tests unitaires) : aucun acces base.
 */
final class CatalogFactory
{
    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-10 10:00:00');
    }

    public static function city(string $code = 'tunis-ville'): City
    {
        $country = new Country('TN', new TranslatedName('Tunisie', 'تونس', 'Tunisia'));
        $region = new Region($country, 'TN-11', new TranslatedName('Tunis', 'تونس', 'Tunis'));

        return new City($region, $code, new TranslatedName($code, $code, $code));
    }

    public static function district(City $city, string $code = 'tunis-lac-1'): District
    {
        return new District($city, $code, new TranslatedName($code, $code, $code));
    }

    public static function type(string $code = 'apartment', PropertyCategory $category = PropertyCategory::Residential, bool $active = true): PropertyType
    {
        return new PropertyType($code, new TranslatedName($code, $code, $code), $category, 10, $active);
    }

    public static function property(
        User $owner,
        ?Organization $organization = null,
        ?PropertyType $type = null,
        ?City $city = null,
        ?District $district = null,
    ): Property {
        $property = new Property(
            $owner,
            $organization,
            $type ?? self::type(),
            $city ?? self::city(),
            $district,
            'EP-2026-'.str_pad((string) random_int(1, 999_999), 6, '0', \STR_PAD_LEFT),
            self::now(),
        );
        $property->changeDetails(new PropertyDetails(livingArea: 90, rooms: 3, bedrooms: 2, bathrooms: 1), self::now());

        return $property;
    }

    public static function salePrice(int $millimes = 250_000_000): Price
    {
        return Price::fixed(Money::of($millimes, 'TND'));
    }

    public static function rentPrice(int $millimes = 900_000, RentPeriod $period = RentPeriod::Month): Price
    {
        return Price::fixed(Money::of($millimes, 'TND'), $period);
    }

    /**
     * Brouillon complet (titre, description, contact) pret a etre soumis.
     */
    public static function listing(Property $property, Operation $operation = Operation::Sale, ?Price $price = null, ?User $actor = null): Listing
    {
        $listing = Listing::draft(
            $property,
            $operation,
            'EM-2026-'.str_pad((string) random_int(1, 999_999), 6, '0', \STR_PAD_LEFT),
            'Bel appartement lumineux a Tunis',
            'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.',
            $price ?? (Operation::Rent === $operation ? self::rentPrice() : self::salePrice()),
            $actor ?? $property->getOwner(),
            self::now(),
        );
        $listing->changeContact('Contact Test', '+21620123456', null, self::now());

        return $listing;
    }

    /**
     * Amene une annonce (brouillon) a l'etat voulu en suivant le chemin nominal du cycle de vie.
     */
    public static function walkTo(Listing $listing, ListingStatus $status, ?User $actor = null): Listing
    {
        $now = self::now();
        $apply = static function (ListingTransition $t, ?string $reason = null) use ($listing, $actor, $now): void {
            $listing->apply($t, $actor, $reason, $now);
        };

        $paths = [
            ListingStatus::Draft->value => [],
            ListingStatus::Submitted->value => [ListingTransition::Submit],
            ListingStatus::InModeration->value => [ListingTransition::Submit, ListingTransition::StartModeration],
            ListingStatus::NeedsCorrection->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::RequestCorrection],
            ListingStatus::Rejected->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Reject],
            ListingStatus::Published->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish],
            ListingStatus::Reserved->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::Reserve],
            ListingStatus::Sold->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::MarkSold],
            ListingStatus::Rented->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::MarkRented],
            ListingStatus::Suspended->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::Suspend],
            ListingStatus::Expired->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::Expire],
            ListingStatus::Archived->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::Archive],
            ListingStatus::Deleted->value => [ListingTransition::Delete],
            ListingStatus::Cancelled->value => [ListingTransition::Submit, ListingTransition::StartModeration, ListingTransition::Publish, ListingTransition::Reserve, ListingTransition::CancelReservation],
        ];

        foreach ($paths[$status->value] as $transition) {
            $apply($transition, $transition->requiresReason() ? 'Motif de test' : null);
        }

        return $listing;
    }
}
