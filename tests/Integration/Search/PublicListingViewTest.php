<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Property\Domain\Operation;
use App\Search\Domain\PublicStatus;

/**
 * La fiche publique en DTO : contenu complet, vie privee (adresse, coordonnees exactes, contact) absente MEME quand l'adresse n'est pas masquee.
 */
final class PublicListingViewTest extends SearchDatabaseTestCase
{
    public function testTheViewCarriesTheContentButNeverContactOrAddress(): void
    {
        $organization = $this->newOrganization('agence-vue');
        $this->em->flush();
        $listing = $this->fixtures->listing([
            'title' => 'Villa vue mer',
            'description' => "Premiere ligne\nSeconde ligne <b>gras</b>",
            'type' => 'villa',
            'city' => 'la-marsa',
            'amenities' => ['pool', 'parking'],
            'photos' => 3,
            'area' => 220,
            'land' => 600,
            'lat' => '36.878912',
            'lng' => '10.324488',
            'hideAddress' => false,
            'addressLine' => '8 rue des Orangers',
            'contactName' => 'Monsieur Prive',
            'contactPhone' => '+21698765432',
            'contactEmail' => 'prive@example.test',
            'organization' => $this->em->getReference(\App\Identity\Domain\Organization::class, $organization->getId()),
        ]);

        $view = $this->query->findByReference($listing->getReference(), 'fr');

        self::assertNotNull($view);
        self::assertSame(PublicStatus::Available, $view->status);
        self::assertSame('Villa vue mer', $view->title);
        self::assertSame("Premiere ligne\nSeconde ligne <b>gras</b>", $view->description, 'Raw text: the template escapes it');
        self::assertSame('La Marsa', $view->cityName);
        self::assertSame('Villa', $view->typeName);
        self::assertSame(220, $view->livingArea);
        self::assertSame(600, $view->landArea);
        self::assertCount(3, $view->photos);
        self::assertTrue($view->photos[0]->primary);
        self::assertSame('Facade', $view->photos[0]->caption);
        self::assertEqualsCanonicalizing(['pool', 'parking'], array_map(static fn ($a) => $a->code, $view->amenities));
        self::assertSame('Agence agence-vue', $view->agencyName);
        self::assertSame(Operation::Sale, $view->operation);
        self::assertSame($listing->getReference().'-villa-vue-mer', $view->urlKey);

        // Vie privee : ni l'adresse, ni les coordonnees exactes, ni le contact, y compris dans la forme serialisee du DTO.
        $dump = serialize($view).json_encode($view, \JSON_THROW_ON_ERROR);
        foreach (['Orangers', '36.878912', '10.324488', '36.8789', '10.3245', 'Monsieur Prive', '98765432', 'prive@example.test'] as $secret) {
            self::assertStringNotContainsString($secret, $dump, $secret);
        }
        self::assertNotNull($view->location);
        self::assertEqualsWithDelta(36.88, $view->location->latitude, 1e-9);
        self::assertEqualsWithDelta(10.32, $view->location->longitude, 1e-9);
    }

    public function testHiddenAddressAlsoGivesOnlyTheZone(): void
    {
        $listing = $this->fixtures->listing(['lat' => '36.123456', 'lng' => '10.654321', 'hideAddress' => true, 'addressLine' => 'Rue secrete']);

        $view = $this->query->findByReference($listing->getReference(), 'en');

        self::assertEqualsWithDelta(36.12, $view?->location?->latitude, 1e-9);
        self::assertEqualsWithDelta(10.65, $view?->location?->longitude, 1e-9);
        self::assertStringNotContainsString('secrete', serialize($view));
    }

    public function testNoCoordinatesMeansNoLocation(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Sans coordonnees']);

        self::assertNull($this->query->findByReference($listing->getReference(), 'fr')?->location);
    }

    public function testNamesFollowTheRequestedLanguage(): void
    {
        $listing = $this->fixtures->listing(['city' => 'tunis-ville', 'district' => 'tunis-lac-1', 'type' => 'apartment']);

        $fr = $this->query->findByReference($listing->getReference(), 'fr');
        $ar = $this->query->findByReference($listing->getReference(), 'ar');
        $en = $this->query->findByReference($listing->getReference(), 'en');
        $unknown = $this->query->findByReference($listing->getReference(), 'de');

        self::assertNotNull($fr);
        self::assertNotNull($ar);
        self::assertNotNull($en);
        self::assertNotNull($unknown);
        self::assertSame('Lac 1', $fr->districtName);
        self::assertSame('البحيرة 1', $ar->districtName);
        self::assertNotSame($ar->cityName, $fr->cityName);
        self::assertNotSame($en->typeName, $ar->typeName);
        self::assertSame($fr->cityName, $unknown->cityName, 'Unknown language falls back to French');
    }

    public function testLatestListsOnlyAvailableOnesNewestFirstAndBounded(): void
    {
        $old = $this->fixtures->listing(['title' => 'Ancienne', 'publishedDaysAgo' => 20]);
        $new = $this->fixtures->listing(['title' => 'Recente', 'publishedDaysAgo' => 1]);
        $this->fixtures->listing(['title' => 'Brouillon', 'status' => 'draft']);

        $latest = $this->query->latest('fr', 8);

        self::assertSame([$new->getReference(), $old->getReference()], array_map(static fn ($c) => $c->reference, $latest));
        self::assertCount(1, $this->query->latest('fr', 1));
    }
}
