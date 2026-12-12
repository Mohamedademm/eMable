<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Domain;

use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingCompleteness;
use App\Property\Domain\ListingFingerprint;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PropertyCategory;
use App\Property\Domain\PropertyDetails;
use App\Shared\Domain\Money\Money;
use App\Tests\Support\CatalogFactory;
use PHPUnit\Framework\TestCase;

final class ListingTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        $this->owner = new User('proprietaire@example.test', CatalogFactory::now());
    }

    public function testADraftStartsInDraftWithItsFirstPriceAndHistoryRows(): void
    {
        $listing = CatalogFactory::listing(CatalogFactory::property($this->owner));

        self::assertSame(ListingStatus::Draft, $listing->getStatus());
        self::assertCount(1, $listing->getPriceHistory());
        self::assertCount(1, $listing->getStatusHistory());
        self::assertNotNull($listing->getDuplicateFingerprint());
        self::assertFalse($listing->isPubliclyVisible());
    }

    public function testEveryEffectivePriceChangeAddsAHistoryRowAndAnIdenticalPriceAddsNone(): void
    {
        $listing = CatalogFactory::listing(CatalogFactory::property($this->owner));
        $now = CatalogFactory::now();

        self::assertNull($listing->changePrice(CatalogFactory::salePrice(), $this->owner, $now), 'same price: no row');
        self::assertCount(1, $listing->getPriceHistory());

        self::assertNotNull($listing->changePrice(CatalogFactory::salePrice(240_000_000), $this->owner, $now));
        self::assertNotNull($listing->changePrice(Price::onRequest(), $this->owner, $now));
        self::assertNotNull($listing->changePrice(CatalogFactory::salePrice(260_000_000), $this->owner, $now));

        $history = $listing->getPriceHistory();
        self::assertCount(4, $history);
        self::assertSame(250_000_000, $history[0]->getPrice()->amount());
        self::assertSame(240_000_000, $history[1]->getPrice()->amount());
        self::assertNull($history[2]->getPrice()->amount());
        self::assertSame(260_000_000, $listing->getPrice()->amount());
        self::assertSame($this->owner, $history[1]->getChangedBy());
    }

    public function testThePriceMustMatchTheOperation(): void
    {
        $property = CatalogFactory::property($this->owner);

        $this->assertCode('property.price.invalid', fn () => CatalogFactory::listing($property, Operation::Rent, CatalogFactory::salePrice()));
        $this->assertCode('property.price.invalid', fn () => CatalogFactory::listing($property, Operation::Sale, CatalogFactory::rentPrice()));

        $sale = CatalogFactory::listing($property);
        $this->assertCode('property.price.invalid', fn () => $sale->changePrice(CatalogFactory::rentPrice(), $this->owner, CatalogFactory::now()));
        self::assertCount(1, $sale->getPriceHistory(), 'a refused change leaves no history');
    }

    public function testThePriceIsLockedOnceTheListingIsSoldRejectedOrInModeration(): void
    {
        foreach ([ListingStatus::Sold, ListingStatus::Rejected, ListingStatus::InModeration, ListingStatus::Submitted, ListingStatus::Expired] as $status) {
            $listing = CatalogFactory::walkTo(CatalogFactory::listing(CatalogFactory::property($this->owner)), $status);
            $this->assertCode('property.listing.price_locked', fn () => $listing->changePrice(CatalogFactory::salePrice(1_000), $this->owner, CatalogFactory::now()));
        }

        $published = CatalogFactory::walkTo(CatalogFactory::listing(CatalogFactory::property($this->owner)), ListingStatus::Published);
        self::assertNotNull($published->changePrice(CatalogFactory::salePrice(1_000), $this->owner, CatalogFactory::now()), 'a published listing may drop its price');
    }

    public function testContentIsEditableOnlyInDraftOrNeedsCorrection(): void
    {
        $now = CatalogFactory::now();
        foreach ([ListingStatus::Draft, ListingStatus::NeedsCorrection] as $status) {
            $listing = CatalogFactory::walkTo(CatalogFactory::listing(CatalogFactory::property($this->owner)), $status);
            $listing->editContent('Nouveau titre complet', 'Nouvelle description suffisamment longue pour passer.', $now);
            self::assertSame('Nouveau titre complet', $listing->getTitle());
        }
        foreach ([ListingStatus::Submitted, ListingStatus::InModeration, ListingStatus::Published, ListingStatus::Sold] as $status) {
            $listing = CatalogFactory::walkTo(CatalogFactory::listing(CatalogFactory::property($this->owner)), $status);
            $this->assertCode('property.listing.content_locked', fn () => $listing->editContent('Titre', 'Description', $now));
            $this->assertCode('property.listing.content_locked', fn () => $listing->changeContact('A', null, null, $now));
        }
    }

    public function testTextIsPlainAndBounded(): void
    {
        $property = CatalogFactory::property($this->owner);
        $make = fn (string $title, string $description) => Listing::draft($property, Operation::Sale, 'EM-2026-000001', $title, $description, CatalogFactory::salePrice(), $this->owner, CatalogFactory::now());

        $this->assertCode('property.listing.text_invalid', fn () => $make(str_repeat('x', 161), 'ok'));
        $this->assertCode('property.listing.text_invalid', fn () => $make("Titre\non deux lignes", 'ok'));
        $this->assertCode('property.listing.text_invalid', fn () => $make('Titre', "nul\x00byte"));
        $this->assertCode('property.listing.text_invalid', fn () => $make('Titre', str_repeat('x', 10_001)));

        $listing = $make('  <b>Titre</b>  ', "Ligne 1\r\nLigne 2");
        self::assertSame('<b>Titre</b>', $listing->getTitle(), 'stored as is: Twig escapes at output, no HTML is interpreted');
        self::assertSame("Ligne 1\nLigne 2", $listing->getDescription());
    }

    public function testContactIsValidated(): void
    {
        $listing = CatalogFactory::listing(CatalogFactory::property($this->owner));
        $now = CatalogFactory::now();

        $this->assertCode('property.listing.text_invalid', fn () => $listing->changeContact(null, 'pas un telephone', null, $now));
        $this->assertCode('property.listing.text_invalid', fn () => $listing->changeContact(null, null, 'pas-un-email', $now));

        $listing->changeContact(' Nadia ', ' +216 20 123 456 ', ' Nadia@Example.TEST ', $now);
        self::assertSame('Nadia', $listing->getContactName());
        self::assertSame('+216 20 123 456', $listing->getContactPhone());
        self::assertSame('nadia@example.test', $listing->getContactEmail());
    }

    public function testCompletenessReportsEachMissingFieldAndExternalLinks(): void
    {
        $property = CatalogFactory::property($this->owner, type: CatalogFactory::type('apartment'));
        $incomplete = Listing::draft($property, Operation::Sale, 'EM-2026-000002', 'Court', 'Trop court', CatalogFactory::salePrice(), $this->owner, CatalogFactory::now());

        $missing = ListingCompleteness::missingFields($incomplete);
        self::assertContains('title', $missing);
        self::assertContains('description', $missing);
        self::assertContains('contact', $missing);
        self::assertNotContains('area', $missing);

        self::assertSame([], ListingCompleteness::missingFields(CatalogFactory::listing($property)));
        self::assertSame(['media'], ListingCompleteness::missingFields(CatalogFactory::listing($property), 0, true));
        self::assertSame([], ListingCompleteness::missingFields(CatalogFactory::listing($property), 1, true));

        $linked = CatalogFactory::listing($property);
        $linked->editContent('Appartement a vendre a Tunis', 'Contactez-moi sur www.agence-fantome.com pour plus de details sur le bien.', CatalogFactory::now());
        self::assertSame(['external_links'], ListingCompleteness::missingFields($linked));

        $linked->editContent('Appartement a vendre a Tunis', 'Voir https://example.test/annonce pour plus de details sur le bien en question.', CatalogFactory::now());
        self::assertSame(['external_links'], ListingCompleteness::missingFields($linked));
    }

    public function testExternalLinksAreDetectedThroughShortenersInvisibleCharactersAndTheContactName(): void
    {
        $property = CatalogFactory::property($this->owner, type: CatalogFactory::type('apartment'));
        $now = CatalogFactory::now();

        $descriptions = [
            'shortener with path' => 'Appartement de trois pieces, details sur bit.ly/x pour plus de renseignements.',
            'shortener without path' => 'Appartement de trois pieces, details via tinyurl.com pour plus de renseignements.',
            'generic domain and path' => 'Appartement de trois pieces, voir agence-fantome.xyz/annonce pour les details.',
            'zero-width space' => "Appartement de trois pieces, voir evil\u{200B}.com pour plus de renseignements.",
            'soft hyphen and bidi mark' => "Appartement de trois pieces, voir ev\u{00AD}il.c\u{200F}om pour plus de details.",
            'fullwidth characters' => 'Appartement de trois pieces, voir ｗｗｗ．evil．ｃｏｍ pour plus de details.',
            'ideographic full stop' => "Appartement de trois pieces, voir evil\u{3002}com pour plus de renseignements.",
        ];
        foreach ($descriptions as $label => $description) {
            $listing = CatalogFactory::listing($property);
            $listing->editContent('Appartement a vendre a Tunis', $description, $now);
            self::assertSame(['external_links'], ListingCompleteness::missingFields($listing), $label);
        }

        $title = CatalogFactory::listing($property);
        $title->editContent("Appartement wa.me/216\u{200B}20123456", 'Appartement de trois pieces au deuxieme etage, proche des commerces.', $now);
        self::assertContains('external_links', ListingCompleteness::missingFields($title), 'title is checked too');

        $contact = CatalogFactory::listing($property);
        $contact->changeContact('Visitez bit.ly/x', '+21620123456', null, $now);
        self::assertSame(['external_links'], ListingCompleteness::missingFields($contact), 'contact name is shown publicly: same rule');

        $clean = CatalogFactory::listing($property);
        $clean->editContent('Appartement a vendre a Tunis', 'Appartement de 3 pieces, 90 m2 a 250.000 TND, etage 2/5, proche du metro.', $now);
        self::assertSame([], ListingCompleteness::missingFields($clean), 'ordinary figures and slashes are not links');
    }

    public function testBidiControlsAreRefusedInSingleLineFieldsButArabicTextIsAccepted(): void
    {
        $property = CatalogFactory::property($this->owner, type: CatalogFactory::type('apartment'));
        $now = CatalogFactory::now();

        $title = CatalogFactory::listing($property);
        $title->editContent("Appartement \u{202E}etisnoc a vendre", 'Appartement de trois pieces au deuxieme etage, proche des commerces.', $now);
        self::assertSame(['title'], ListingCompleteness::missingFields($title));

        $contact = CatalogFactory::listing($property);
        $contact->changeContact("Nadia \u{2066}Ben Salah", '+21620123456', null, $now);
        self::assertSame(['contact'], ListingCompleteness::missingFields($contact));

        $arabic = CatalogFactory::listing($property);
        $arabic->editContent('شقة جميلة للبيع في تونس', 'شقة من ثلاث غرف في الطابق الثاني، قريبة من المحلات ووسائل النقل.', $now);
        $arabic->changeContact('نادية بن صالح', '+21620123456', null, $now);
        self::assertSame([], ListingCompleteness::missingFields($arabic));
    }

    public function testCompletenessNeedsALandAreaForLandAndRoomsForResidential(): void
    {
        $land = CatalogFactory::property($this->owner, type: CatalogFactory::type('land', PropertyCategory::Land));
        $land->changeDetails(new PropertyDetails(livingArea: 50), CatalogFactory::now());
        self::assertContains('area', ListingCompleteness::missingFields(CatalogFactory::listing($land)));
        $land->changeDetails(new PropertyDetails(landArea: 500), CatalogFactory::now());
        self::assertSame([], ListingCompleteness::missingFields(CatalogFactory::listing($land)));

        $flat = CatalogFactory::property($this->owner);
        $flat->changeDetails(new PropertyDetails(livingArea: 80), CatalogFactory::now());
        self::assertContains('rooms', ListingCompleteness::missingFields(CatalogFactory::listing($flat)));
    }

    public function testFingerprintIgnoresSmallAreaDifferencesButNotPriceOperationOrPlace(): void
    {
        $city = CatalogFactory::city();
        $a = CatalogFactory::property($this->owner, city: $city);
        $b = CatalogFactory::property($this->owner, city: $city);
        $b->changeDetails(new PropertyDetails(livingArea: 91, rooms: 3), CatalogFactory::now());
        $price = CatalogFactory::salePrice();

        self::assertSame(
            ListingFingerprint::compute($a, Operation::Sale, $price),
            ListingFingerprint::compute($b, Operation::Sale, $price),
            '90 m2 and 91 m2 round to the same 5 m2 step',
        );

        $far = CatalogFactory::property($this->owner, city: $city);
        $far->changeDetails(new PropertyDetails(livingArea: 140, rooms: 3), CatalogFactory::now());
        $district = CatalogFactory::property($this->owner, city: $city, district: CatalogFactory::district($city));

        $base = ListingFingerprint::compute($a, Operation::Sale, $price);
        self::assertNotSame($base, ListingFingerprint::compute($far, Operation::Sale, $price), 'another surface');
        self::assertNotSame($base, ListingFingerprint::compute($a, Operation::Sale, CatalogFactory::salePrice(1)), 'another price');
        self::assertNotSame($base, ListingFingerprint::compute($a, Operation::Rent, CatalogFactory::rentPrice()), 'another operation');
        self::assertNotSame($base, ListingFingerprint::compute($district, Operation::Sale, $price), 'another place');
        self::assertNotSame($base, ListingFingerprint::compute($a, Operation::Sale, Price::fixed(Money::of(250_000_000, 'EUR'))), 'another currency');
    }

    private function assertCode(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected error '.$code);
        } catch (PropertyError $e) {
            self::assertSame($code, $e->getErrorCode());
        }
    }
}
