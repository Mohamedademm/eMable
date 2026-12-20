<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PriceMode;
use App\Property\Domain\Property;
use App\Property\Domain\PropertyDetails;
use App\Shared\Domain\Money\Money;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Persistance reelle : references par sequence, historique des prix, vecteur de recherche, mises a jour du bien.
 */
final class ListingPersistenceTest extends PropertyDatabaseTestCase
{
    public function testReferencesFollowTheEmFormatAreUniqueAndIncrease(): void
    {
        $references = [];
        for ($i = 0; $i < 4; ++$i) {
            $property = $this->createProperty($this->alice, null, $this->city('tunis-ville'));
            $listing = $this->createDraft($this->alice, $property, 0 === $i % 2 ? Operation::Sale : Operation::Rent);
            $references[] = [$property->getReference(), $listing->getReference()];
        }

        $numbers = [];
        foreach ($references as [$propertyRef, $listingRef]) {
            self::assertMatchesRegularExpression('/^EP-\d{4}-\d{6}$/D', $propertyRef);
            self::assertMatchesRegularExpression('/^EM-\d{4}-\d{6}$/D', $listingRef);
            self::assertSame(date('Y'), substr($listingRef, 3, 4));
            $numbers[] = (int) substr($listingRef, -6);
        }
        self::assertSame($numbers, array_values(array_unique($numbers)));
        $sorted = $numbers;
        sort($sorted);
        self::assertSame($sorted, $numbers, 'strictly increasing');
        self::assertCount(8, array_unique(array_merge(...$references)));
    }

    public function testTheReferenceIsNeverDerivedFromTheInternalIdentifier(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));

        self::assertStringNotContainsString(substr(str_replace('-', '', $listing->getId()->toRfc4122()), 0, 6), str_replace('-', '', $listing->getReference()));
        self::assertNotSame($listing->getReference(), $this->createDraft($this->bob, $this->createProperty($this->bob))->getReference());
    }

    public function testDuplicateReferencesAreRefusedByTheDatabase(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $other = $this->createDraft($this->bob, $this->createProperty($this->bob));

        $violation = $this->violation(fn () => $this->connection->executeStatement('UPDATE listing SET reference = ? WHERE id = ?', [$listing->getReference(), $other->getId()->toRfc4122()]));
        self::assertSame('23505', $violation->getSQLState());
    }

    public function testEachEffectivePriceChangeInsertsOneHistoryRowInTheDatabase(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $id = $listing->getId()->toRfc4122();
        self::assertSame(1, $this->countRows('price_history', 'listing_id', $id), 'creation');

        self::assertFalse($this->listings()->changePrice($this->alice, $listing, Price::fixed(Money::of(250_000_000, 'TND'))), 'identical price');
        self::assertTrue($this->listings()->changePrice($this->alice, $listing, Price::fixed(Money::of(240_000_000, 'TND'))));
        self::assertTrue($this->listings()->changePrice($this->alice, $listing, Price::onRequest()));
        self::assertTrue($this->listings()->changePrice($this->alice, $listing, Price::fixed(Money::of(230_000_000, 'TND'))));

        self::assertSame(4, $this->countRows('price_history', 'listing_id', $id));
        self::assertSame(3, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'property.listing.price_changed' AND subject_id = ?", [$id]));
        self::assertSame(
            ['fixed:250000000', 'fixed:240000000', 'on_request:', 'fixed:230000000'],
            $this->connection->fetchFirstColumn("SELECT mode || ':' || coalesce(amount::text, '') FROM price_history WHERE listing_id = ? ORDER BY changed_at, id", [$id]),
        );

        $this->em->clear();
        $reloaded = $this->em->getRepository(Listing::class)->find($listing->getId());
        self::assertNotNull($reloaded);
        self::assertSame(230_000_000, $reloaded->getPrice()->amount());
        self::assertSame('TND', $reloaded->getPrice()->currency());
        self::assertSame($this->alice->getId()->toRfc4122(), $reloaded->getPriceHistory()[1]->getChangedBy()?->getId()->toRfc4122());
    }

    public function testAnotherUserCannotChangeThePrice(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));

        $this->expectException(AccessDeniedException::class);
        try {
            $this->listings()->changePrice($this->bob, $listing, Price::free());
        } finally {
            self::assertSame(1, $this->countRows('price_history', 'listing_id', $listing->getId()->toRfc4122()));
            self::assertSame(250_000_000, $listing->getPrice()->amount());
        }
    }

    public function testAnAmountAtTheLimitOfThePhpIntegerRoundTrips(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice), Operation::Sale, Price::fixed(Money::of(9_000_000_000_000, 'TND')));
        $this->em->clear();

        $reloaded = $this->em->getRepository(Listing::class)->find($listing->getId());
        self::assertNotNull($reloaded);
        self::assertSame(9_000_000_000_000, $reloaded->getPrice()->amount());
        self::assertSame('9000000000.000', $reloaded->getPrice()->money?->toDecimalString());
    }

    public function testTheSearchVectorIsMaintainedByTheDatabaseAndFollowsTitleAndDescription(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $id = $listing->getId()->toRfc4122();

        $vector = (string) $this->connection->fetchOne('SELECT search_vector::text FROM listing WHERE id = ?', [$id]);
        self::assertStringContainsString("'lumineux':", $vector);
        self::assertStringContainsString("'transports':", $vector);

        $this->listings()->editContent($this->alice, $listing, 'Villa avec piscine a Hammamet', 'Grande villa familiale avec jardin et piscine, a cinq minutes de la plage.');
        $matches = fn (string $query): int => (int) $this->connection->fetchOne("SELECT COUNT(*) FROM listing WHERE id = ? AND search_vector @@ to_tsquery('simple', ?)", [$id, $query]);

        self::assertSame(1, $matches('piscine'));
        self::assertSame(1, $matches('hammamet & villa'));
        self::assertSame(0, $matches('lumineux'), 'the old words are gone');
    }

    /** Depuis le Lot 4.A la requete est normalisee comme le vecteur (emable_search_normalize, decision plein texte unique). */
    public function testArabicTextIsSearchable(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $this->listings()->editContent($this->alice, $listing, 'شقة جميلة في المرسى', 'شقة من ثلاث غرف في الطابق الثاني قرب الشاطئ والمحلات التجارية.');

        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM listing WHERE id = ? AND search_vector @@ to_tsquery('simple', emable_search_normalize('المرسى'))", [$listing->getId()->toRfc4122()]));
    }

    public function testASearchVectorIndexExistsAndIsGin(): void
    {
        $method = $this->connection->fetchOne("SELECT am.amname FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid JOIN pg_am am ON am.oid = c.relam WHERE c.relname = 'idx_listing_search_vector'");
        self::assertSame('gin', $method);
    }

    public function testPartialAndCompositeIndexesExist(): void
    {
        $indexes = $this->connection->fetchFirstColumn("SELECT indexname FROM pg_indexes WHERE tablename IN ('listing', 'property') ORDER BY indexname");

        foreach (['idx_listing_published_price', 'idx_listing_published_expiry', 'uniq_listing_active_per_operation', 'idx_property_city_type', 'idx_property_owner', 'idx_property_organization'] as $expected) {
            self::assertContains($expected, $indexes);
        }
        $definition = (string) $this->connection->fetchOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'idx_property_city_type'");
        self::assertMatchesRegularExpression('/\(city_id, type_id\)/', $definition);
        self::assertStringContainsString('published', (string) $this->connection->fetchOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'idx_listing_published_price'"));
    }

    public function testPropertyRoundTripWithLocationAmenitiesAndDetails(): void
    {
        $property = $this->createProperty($this->alice, null, $this->city('tunis-ville'), $this->district('tunis-lac-1'));
        $this->properties()->relocate($this->alice, $property, $this->city('tunis-ville'), $this->district('tunis-lac-1'), '5 rue du Lac', '36.832000', '10.236000', true);
        $this->properties()->syncAmenities($this->alice, $property, [$this->amenity('parking'), $this->amenity('elevator'), $this->amenity('parking')]);
        $this->em->clear();

        $reloaded = $this->em->getRepository(Property::class)->find($property->getId());
        self::assertNotNull($reloaded);
        self::assertSame('tunis-lac-1', $reloaded->getDistrict()?->getCode());
        self::assertSame('36.832000', $reloaded->getLatitude());
        self::assertSame(90, $reloaded->getLivingArea());
        $codes = array_map(static fn ($a): string => $a->getCode(), $reloaded->getAmenities());
        sort($codes);
        self::assertSame(['elevator', 'parking'], $codes);
        self::assertNull($reloaded->publicAddressLine());
        self::assertSame(['latitude' => '36.83', 'longitude' => '10.24'], $reloaded->publicCoordinates());
        self::assertSame(2, $this->countRows('property_amenity', 'property_id', $property->getId()->toRfc4122()));
    }

    public function testThePropertyIsFrozenWhileAnyListingIsSubmittedOrPublished(): void
    {
        $property = $this->createProperty($this->alice);
        $listing = $this->createDraft($this->alice, $property);

        // brouillon : modifiable
        $this->properties()->changeDetails($this->alice, $property, new PropertyDetails(livingArea: 100, rooms: 4));
        self::assertSame(100, $property->getLivingArea());

        $this->bring($listing, ListingStatus::Published, $this->alice);
        try {
            $this->properties()->changeDetails($this->alice, $property, new PropertyDetails(livingArea: 500, rooms: 9));
            self::fail('A published listing must not be altered through its property.');
        } catch (\App\Property\Domain\Exception\PropertyError $e) {
            self::assertSame('property.listing.content_locked', $e->getErrorCode());
        }
        self::assertSame(100, $property->getLivingArea());

        // vendue : le bien se libere
        $this->transitions()->apply($listing, \App\Property\Domain\ListingTransition::MarkSold, $this->alice);
        $this->properties()->changeDetails($this->alice, $property, new PropertyDetails(livingArea: 120, rooms: 4));
        self::assertSame(120, $property->getLivingArea());
    }

    public function testOnlyTheOwnerOrAnAuthorisedMemberChangesAProperty(): void
    {
        $mine = $this->createProperty($this->alice);
        $agencys = $this->createProperty($this->aAgent, $this->agencyA);

        foreach ([[$mine, $this->bob], [$mine, $this->aManager], [$agencys, $this->alice], [$agencys, $this->bManager], [$agencys, $this->aAssistant], [$mine, $this->moderator]] as [$property, $actor]) {
            try {
                $this->properties()->changeDetails($actor, $property, new PropertyDetails(livingArea: 1, rooms: 1));
                self::fail('Must be refused.');
            } catch (AccessDeniedException) {
                self::assertSame(90, $property->getLivingArea());
            }
        }

        $this->properties()->changeDetails($this->aManager, $agencys, new PropertyDetails(livingArea: 95, rooms: 3));
        self::assertSame(95, $agencys->getLivingArea());
    }

    public function testCreatingAPropertyForAnAgencyNeedsTheCreatePermissionInThatAgency(): void
    {
        $property = $this->properties()->create($this->aAgent, $this->agencyA, $this->type(), $this->city());
        self::assertSame($this->agencyA->getId()->toRfc4122(), $property->getOrganization()?->getId()->toRfc4122());
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'property.property.created' AND organization_id = ?", [$this->agencyA->getId()->toRfc4122()]));

        foreach ([[$this->aAssistant, $this->agencyA], [$this->bManager, $this->agencyA], [$this->alice, $this->agencyA], [$this->moderator, $this->agencyB]] as [$actor, $agency]) {
            try {
                $this->properties()->create($actor, $agency, $this->type(), $this->city());
                self::fail('Must be refused.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnInactivePropertyTypeCannotBeChosen(): void
    {
        $this->connection->executeStatement("UPDATE property_type SET active = false WHERE code = 'villa'");
        $this->em->refresh($this->type('villa'));

        try {
            $this->properties()->create($this->alice, null, $this->type('villa'), $this->city());
            self::fail('Inactive type.');
        } catch (\App\Property\Domain\Exception\PropertyError $e) {
            self::assertSame('property.reference.unknown', $e->getErrorCode());
        }
        $this->properties()->create($this->alice, null, $this->type('apartment'), $this->city());
        self::assertSame(PriceMode::Fixed, $this->createDraft($this->alice, $this->createProperty($this->alice))->getPrice()->mode);
    }
}
