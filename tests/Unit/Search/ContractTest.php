<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use App\Search\Domain\CityStatistics;
use App\Search\Domain\FilterOptions;
use App\Search\Domain\ListingReference;
use App\Search\Domain\ListingSlug;
use App\Search\Domain\PublicCard;
use App\Search\Domain\PublicListingView;
use App\Search\Domain\PublicStatus;
use App\Search\Domain\SearchResult;
use PHPUnit\Framework\TestCase;

/**
 * Contrat FIGE du module pour 4.B/4.C/4.S : la forme des DTO et des identifiants publics.
 */
final class ContractTest extends TestCase
{
    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function properties(string $class): array
    {
        return array_map(static fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass($class))->getProperties());
    }

    public function testPublicDtosCarryNoContactNoAddressAndNoInternalId(): void
    {
        foreach ([PublicCard::class, PublicListingView::class] as $class) {
            foreach (self::properties($class) as $property) {
                self::assertDoesNotMatchRegularExpression('/contact|phone|email|mail|address|street|latitude|longitude|^id$|^(listing|property|user|owner|organization)Id$|owner|user/i', $property, $class.'::$'.$property);
            }
        }
    }

    public function testTheCardContractIsFrozen(): void
    {
        self::assertSame(
            ['reference', 'urlKey', 'title', 'operation', 'price', 'typeCode', 'typeName', 'cityCode', 'cityName', 'districtName', 'area', 'rooms', 'bedrooms', 'bathrooms', 'newBuild', 'photoId', 'photoCaption', 'agencyName', 'publishedAt'],
            self::properties(PublicCard::class),
        );
        self::assertSame(['items', 'total', 'totalCapped', 'page', 'perPage'], self::properties(SearchResult::class));
        self::assertSame(['types', 'regions', 'cities', 'districts', 'amenities'], self::properties(FilterOptions::class));
        self::assertSame(['cityCode', 'cityName', 'regionName', 'publishedCount', 'priceRanges'], self::properties(CityStatistics::class));
        self::assertSame(['available', 'reserved', 'gone'], array_map(static fn (PublicStatus $s): string => $s->value, PublicStatus::cases()));
    }

    public function testResultPagingIsBounded(): void
    {
        $result = new SearchResult([], 1000, true, 1, 24);

        self::assertSame(40, $result->pageCount());
        self::assertTrue($result->isTruncatedByThePageCap());
        self::assertSame(1, (new SearchResult([], 0, false, 1, 24))->pageCount());
        self::assertSame(2, (new SearchResult([], 25, false, 1, 24))->pageCount());
        self::assertFalse((new SearchResult([], 25, false, 1, 24))->isTruncatedByThePageCap());
        self::assertTrue((new SearchResult([], 961, false, 1, 24))->isTruncatedByThePageCap());
    }

    public function testListingSlugIsAsciiAndBounded(): void
    {
        self::assertSame('bel-appartement-a-tunis', ListingSlug::fromTitle('Bel appartement à Tunis !'));
        self::assertSame('', ListingSlug::fromTitle('!!!'));
        self::assertSame('EM-2026-000001', ListingSlug::urlKey('EM-2026-000001', '???'));
        self::assertSame('EM-2026-000001-villa-s-3', ListingSlug::urlKey('EM-2026-000001', 'Villa S+3'));
        $arabic = ListingSlug::fromTitle('شقة فاخرة في تونس');
        self::assertMatchesRegularExpression('/\A[a-z0-9-]*\z/', $arabic, 'Never an Arabic character in a path');
        $long = ListingSlug::fromTitle(str_repeat('villa ', 100));
        self::assertLessThanOrEqual(ListingSlug::MAX_LENGTH, \strlen($long));
        self::assertSame('villa-a', ListingSlug::fromTitle('villa-a-'));
        // Un titre piege ne produit ni point, ni barre oblique, ni retour a la ligne, ni caractere de balisage.
        self::assertMatchesRegularExpression('/\A[a-z0-9-]*\z/', ListingSlug::fromTitle("../../x\r\nSet-Cookie: a=b<script>alert(1)</script>"));
    }

    public function testReferencePatternIsStrict(): void
    {
        self::assertSame('EM-2026-000001', ListingReference::normalize(' em-2026-000001 '));
        foreach (['', 'EM-2026-1', 'EP-2026-000001', 'EM-2026-000001-x', '%'] as $bad) {
            self::assertNull(ListingReference::normalize($bad), $bad);
        }
    }
}
