<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;

/**
 * La BASE refuse seule les donnees incoherentes, meme si le domaine est contourne (SQL direct) :
 * prix/devise/mode (CHECK), statut/operation, bornes des coordonnees, une annonce active par (bien, operation).
 * Les etats lus ici viennent du domaine ; les violations sont provoquees en SQL brut.
 */
final class ListingSchemaConstraintsTest extends PropertyDatabaseTestCase
{
    private Property $property;
    private Listing $sale;
    private Listing $rent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->property = $this->createProperty($this->alice);
        $this->sale = $this->createDraft($this->alice, $this->property);
        $this->rent = $this->createDraft($this->alice, $this->property, Operation::Rent);
    }

    public function testAFixedPriceNeedsAnAmountAndACurrency(): void
    {
        foreach (['price_amount = NULL', 'price_currency = NULL', 'price_amount = 0', 'price_amount = -5', "price_currency = 'tnd'", "price_currency = 'T1D'"] as $set) {
            $this->assertCheck('listing_price_coherent', "UPDATE listing SET $set WHERE id = ?", $this->sale);
        }
    }

    public function testAFreeOrOnRequestListingCarriesNoAmountNoCurrencyNoPeriod(): void
    {
        $this->assertCheck('listing_price_coherent', "UPDATE listing SET price_mode = 'free' WHERE id = ?", $this->sale, 'free but amount + currency left');
        $this->assertCheck('listing_price_coherent', "UPDATE listing SET price_mode = 'on_request', price_amount = NULL WHERE id = ?", $this->sale, 'currency left');

        // forme correcte : accepte
        $this->connection->executeStatement("UPDATE listing SET price_mode = 'free', price_amount = NULL, price_currency = NULL WHERE id = ?", [$this->sale->getId()->toRfc4122()]);
        $this->connection->executeStatement("UPDATE listing SET price_mode = 'on_request', price_amount = NULL, price_currency = NULL, rent_period = NULL WHERE id = ?", [$this->rent->getId()->toRfc4122()]);
        self::assertSame('free', $this->connection->fetchOne('SELECT price_mode FROM listing WHERE id = ?', [$this->sale->getId()->toRfc4122()]));
    }

    public function testASalePriceHasNoPeriodAndAFixedRentNeedsOne(): void
    {
        $this->assertCheck('listing_price_coherent', "UPDATE listing SET rent_period = 'month' WHERE id = ?", $this->sale);
        $this->assertCheck('listing_price_coherent', 'UPDATE listing SET rent_period = NULL WHERE id = ?', $this->rent);
        $this->assertCheck('listing_rent_period_valid', "UPDATE listing SET rent_period = 'week' WHERE id = ?", $this->rent);
    }

    public function testPriceHistoryRowsAreCoherentToo(): void
    {
        $id = $this->sale->getId()->toRfc4122();
        $this->assertCheck('price_history_coherent', 'UPDATE price_history SET amount = 0 WHERE listing_id = ?', $this->sale);
        $this->assertCheck('price_history_coherent', "UPDATE price_history SET mode = 'free' WHERE listing_id = ?", $this->sale);
        self::assertSame(1, $this->countRows('price_history', 'listing_id', $id));
    }

    public function testStatusAndOperationAreClosedLists(): void
    {
        $this->assertCheck('listing_status_valid', "UPDATE listing SET status = 'online' WHERE id = ?", $this->sale);
        $this->assertCheck('listing_operation_valid', "UPDATE listing SET operation = 'swap' WHERE id = ?", $this->sale);
    }

    public function testASaleCannotBeRentedNorARentSold(): void
    {
        $this->assertCheck('listing_status_operation_coherent', "UPDATE listing SET status = 'rented', published_at = now() WHERE id = ?", $this->sale);
        $this->assertCheck('listing_status_operation_coherent', "UPDATE listing SET status = 'sold', published_at = now() WHERE id = ?", $this->rent);
    }

    public function testAPublishedListingNeedsItsPublicationStartAndAForwardWindow(): void
    {
        $this->assertCheck('listing_published_has_start', "UPDATE listing SET status = 'published' WHERE id = ?", $this->sale);
        $this->assertCheck('listing_published_has_start', "UPDATE listing SET status = 'reserved' WHERE id = ?", $this->sale);
        $this->assertCheck('listing_publication_window', "UPDATE listing SET published_at = now(), expires_at = now() - interval '1 day' WHERE id = ?", $this->sale);
    }

    public function testCoordinatesMustBeCompleteAndWithinBounds(): void
    {
        $id = $this->property->getId()->toRfc4122();
        foreach (['latitude = 36.8', 'longitude = 10.1', 'latitude = 91, longitude = 10', 'latitude = 36, longitude = -181', 'latitude = -90.1, longitude = 0'] as $set) {
            $violation = $this->violation(fn () => $this->connection->executeStatement("UPDATE property SET $set WHERE id = ?", [$id]));
            self::assertSame('23514', $violation->getSQLState(), $set);
            self::assertStringContainsString('property_coordinates_valid', $violation->getMessage(), $set);
        }

        $this->connection->executeStatement('UPDATE property SET latitude = 90, longitude = -180 WHERE id = ?', [$id]);
        self::assertSame('90.000000', $this->connection->fetchOne('SELECT latitude FROM property WHERE id = ?', [$id]));
    }

    public function testMeasuresMustBePositive(): void
    {
        $id = $this->property->getId()->toRfc4122();
        foreach (['living_area = 0', 'land_area = -3', 'rooms = -1', 'bathrooms = -1'] as $set) {
            $violation = $this->violation(fn () => $this->connection->executeStatement("UPDATE property SET $set WHERE id = ?", [$id]));
            self::assertStringContainsString('property_measures_valid', $violation->getMessage(), $set);
        }
    }

    public function testOnlyOneActiveListingPerPropertyAndOperation(): void
    {
        // $sale occupe deja l'emplacement (brouillon) : une seconde vente active est refusee par le service ET par la base.
        $violation = $this->violation(fn () => $this->connection->executeStatement(
            "INSERT INTO listing (id, status, title, description, price_mode, price_amount, price_currency, rent_period, updated_at, version, operation, reference, created_at, property_id)
             VALUES (gen_random_uuid(), 'draft', 'x', 'y', 'free', NULL, NULL, NULL, now(), 1, 'sale', 'EM-TEST-DUP', now(), ?)",
            [$this->property->getId()->toRfc4122()],
        ));

        self::assertSame('23505', $violation->getSQLState());
        self::assertStringContainsString(ListingRepository::UNIQUE_ACTIVE_INDEX, $violation->getMessage());
        self::assertTrue(ListingRepository::isActiveSlotViolation($violation));
    }

    public function testASaleAndARentalCoexistAndAFinishedListingFreesTheSlot(): void
    {
        self::assertSame(ListingStatus::Draft, $this->sale->getStatus());
        self::assertSame(ListingStatus::Draft, $this->rent->getStatus(), 'sale and rent listings of one property coexist');

        // vente terminee (vendue) : on peut en creer une nouvelle pour le meme bien
        $this->bring($this->sale, ListingStatus::Sold, $this->alice);
        $again = $this->createDraft($this->alice, $this->property);

        self::assertSame(ListingStatus::Draft, $again->getStatus());
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM listing WHERE property_id = ? AND operation = 'sale'", [$this->property->getId()->toRfc4122()]));
    }

    public function testEveryActiveStatusHoldsTheSlotInTheDatabaseAndEveryFinalStatusReleasesIt(): void
    {
        $active = array_map(static fn (ListingStatus $s): string => $s->value, ListingStatus::activeSlot());
        $indexed = $this->connection->fetchOne("SELECT pg_get_expr(indpred, indrelid) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'uniq_listing_active_per_operation'");

        foreach (ListingStatus::cases() as $status) {
            self::assertSame(
                \in_array($status->value, $active, true),
                str_contains((string) $indexed, "'".$status->value."'"),
                'index predicate vs ListingStatus::activeSlot() for '.$status->value,
            );
        }
    }

    public function testTheDomainRefusesWhatTheDatabaseRefuses(): void
    {
        // meme regle des deux cotes : un prix incoherent ne peut pas etre construit
        $this->expectException(\App\Property\Domain\Exception\PropertyError::class);
        Price::fromParts(\App\Property\Domain\PriceMode::Free, 1000, 'TND', null);
    }

    private function assertCheck(string $constraint, string $sql, Listing $listing, string $message = ''): void
    {
        $id = $listing->getId()->toRfc4122();
        $violation = $this->violation(fn () => $this->connection->executeStatement($sql, [$id]));

        self::assertSame('23514', $violation->getSQLState(), $message.' '.$sql);
        self::assertStringContainsString($constraint, $violation->getMessage(), $message.' '.$sql);
    }
}
