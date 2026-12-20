<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use App\Property\Domain\Operation;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchCriteriaParser;
use App\Search\Domain\SortOrder;
use App\Search\Domain\ViewMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchCriteriaParserTest extends TestCase
{
    private SearchCriteriaParser $parser;

    protected function setUp(): void
    {
        $this->parser = new SearchCriteriaParser();
    }

    public function testUnknownAndOutOfRangeParametersAreIgnoredAndAbsentFromTheCanonicalUrl(): void
    {
        $criteria = $this->parser->parse([
            'op' => 'buy',
            'type' => 'apartment',
            'evil' => '1',                          // inconnu
            'op[]' => 'x',                          // inconnu
            'price_min' => '999999999999',          // hors plafond
            'price_max' => '-5',                    // negatif
            'area_min' => '12abc',                  // mal forme
            'rooms' => ['1', '2'],                  // tableau a la place d'un scalaire
            'since' => '45',                        // hors liste (1/7/30)
            'per_page' => '1000',                   // hors liste (12/24/48)
            'bbox' => '10,10,10,10',                // rectangle vide
            'sort' => 'popularity',                 // le tri "popularite" n'existe pas avant le Lot 5
            'view' => 'cinema',
            'city' => 'Tunis; DROP TABLE listing',  // pas un code
            'ref' => 'EM-2026-12',                  // reference tronquee
        ]);

        self::assertSame(Operation::Sale, $criteria->operation);
        self::assertSame('apartment', $criteria->type);
        self::assertNull($criteria->priceMin);
        self::assertNull($criteria->priceMax);
        self::assertNull($criteria->areaMin);
        self::assertNull($criteria->rooms);
        self::assertNull($criteria->sinceDays);
        self::assertNull($criteria->city);
        self::assertNull($criteria->reference);
        self::assertNull($criteria->bbox);
        self::assertSame(SearchCriteria::DEFAULT_PER_PAGE, $criteria->perPage);
        self::assertSame(SortOrder::Newest, $criteria->sort);
        self::assertSame(ViewMode::Grid, $criteria->view);
        // Seuls les criteres valides figurent dans l'URL canonique.
        self::assertSame(['op' => 'buy', 'type' => 'apartment'], $criteria->canonicalQuery());
        self::assertSame('op=buy&type=apartment', $criteria->canonicalQueryString());
        foreach (['evil', 'price_min', 'price_max', 'area_min', 'rooms', 'since', 'per_page', 'bbox', 'sort', 'view', 'city', 'ref'] as $rejected) {
            self::assertContains($rejected, $criteria->ignoredParameters, $rejected);
        }
    }

    public function testTheCanonicalUrlIsStableAndSortedWhateverTheInputOrder(): void
    {
        $a = $this->parser->parse(['type' => 'villa', 'amenity' => ['pool', 'garden', 'pool'], 'op' => 'rent', 'q' => '  jardin   piscine ', 'price_max' => '2000', 'price_min' => '500']);
        $b = $this->parser->parse(['price_min' => '500', 'q' => 'jardin piscine', 'op' => 'RENT', 'price_max' => '2000', 'amenity' => ['garden', 'pool'], 'type' => 'Villa']);

        self::assertSame($a->canonicalQuery(), $b->canonicalQuery());
        self::assertSame(['amenity' => ['garden', 'pool'], 'op' => 'rent', 'price_max' => '2000', 'price_min' => '500', 'q' => 'jardin piscine', 'type' => 'villa'], $a->canonicalQuery());
        // Idempotence : reparser la requete canonique redonne les memes criteres.
        self::assertSame($a->canonicalQuery(), $this->parser->parse($a->canonicalQuery())->canonicalQuery());
    }

    public function testMinGreaterThanMaxIsRejectedAsAPair(): void
    {
        $criteria = $this->parser->parse(['price_min' => '900', 'price_max' => '100', 'area_min' => '50', 'area_max' => '60']);

        self::assertNull($criteria->priceMin);
        self::assertNull($criteria->priceMax);
        self::assertSame(50, $criteria->areaMin);
        self::assertSame(60, $criteria->areaMax);
    }

    public function testPageIsNeverNegativeAndIsKeptWhenBeyondTheCap(): void
    {
        self::assertSame(1, $this->parser->parse(['page' => '0'])->page);
        self::assertSame(1, $this->parser->parse(['page' => '-3'])->page);
        self::assertSame(1, $this->parser->parse(['page' => 'abc'])->page);
        self::assertSame(1, $this->parser->parse(['page' => ['2']])->page);
        self::assertSame(7, $this->parser->parse(['page' => '7'])->page);
        $beyond = $this->parser->parse(['page' => '41']);
        self::assertSame(41, $beyond->page);
        self::assertTrue($beyond->pageIsBeyondTheCap());
        self::assertFalse($this->parser->parse(['page' => '40'])->pageIsBeyondTheCap());
        // Le decalage SQL reste borne, meme avec un numero de page enorme.
        self::assertSame(39 * 24, $beyond->offset());
        self::assertLessThanOrEqual((SearchCriteria::MAX_PAGE - 1) * 48, $this->parser->parse(['page' => '999999', 'per_page' => '48'])->offset());
    }

    public function testTextIsBoundedCleanedAndKeptAsATextNeverAsSyntax(): void
    {
        $long = $this->parser->parse(['q' => str_repeat('appartement ', 500)]);
        self::assertNotNull($long->query);
        self::assertLessThanOrEqual(SearchCriteria::QUERY_MAX_LENGTH, mb_strlen($long->query));
        self::assertLessThanOrEqual(SearchCriteria::QUERY_MAX_WORDS, \count(explode(' ', $long->query)));

        $control = $this->parser->parse(['q' => "bel\x00 \x07appartement\r\n\tvue"]);
        self::assertSame('bel appartement vue', $control->query);

        // Les caracteres speciaux de SQL et de la syntaxe de recherche web sont conserves comme TEXTE (le SQL les lie en parametre).
        self::assertSame("a' OR 1=1); --", $this->parser->parse(['q' => "a' OR 1=1); --"])->query);
        self::assertNull($this->parser->parse(['q' => '   '])->query);
        self::assertNull($this->parser->parse(['q' => ['a']])->query);
        self::assertNull($this->parser->parse(['q' => "\xC3\x28"])->query, 'Invalid UTF-8 is rejected');
        self::assertSame(SortOrder::Relevance, $this->parser->parse(['q' => 'jardin'])->sort);
        // La pertinence sans texte retombe sur "les plus recentes".
        self::assertSame(SortOrder::Newest, $this->parser->parse(['sort' => 'relevance'])->sort);
    }

    public function testAmenitiesAreBoundedToEight(): void
    {
        $codes = array_map(static fn (int $i): string => 'a'.$i, range(1, 12));
        $criteria = $this->parser->parse(['amenity' => $codes]);

        self::assertCount(SearchCriteria::MAX_AMENITIES, $criteria->amenities);
        self::assertContains('amenity', $criteria->ignoredParameters);
        self::assertSame([], $this->parser->parse(['amenity' => 'pool'])->amenities, 'A scalar amenity is not the amenity[] form');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function indexability(): iterable
    {
        yield 'nothing' => [[], true];
        yield 'op alone' => [['op' => 'buy'], true];
        yield 'op + type' => [['op' => 'rent', 'type' => 'villa'], true];
        yield 'op + type + city' => [['op' => 'rent', 'type' => 'villa', 'city' => 'tunis-ville'], true];
        yield 'op + type + city + district' => [['op' => 'buy', 'type' => 'apartment', 'city' => 'tunis-ville', 'district' => 'tunis-lac-1'], true];
        yield 'type without op' => [['type' => 'villa'], false];
        yield 'city without type' => [['op' => 'buy', 'city' => 'tunis-ville'], false];
        yield 'price filter' => [['op' => 'buy', 'price_max' => '300000'], false];
        yield 'sorted' => [['op' => 'buy', 'sort' => 'price_asc'], false];
        yield 'page two' => [['op' => 'buy', 'page' => '2'], false];
        yield 'text search' => [['op' => 'buy', 'q' => 'jardin'], false];
        yield 'list view' => [['op' => 'buy', 'view' => 'list'], false];
        yield 'bbox' => [['op' => 'buy', 'bbox' => '10,35,11,36'], false];
        yield 'amenity' => [['op' => 'buy', 'amenity' => ['pool']], false];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('indexability')]
    public function testOnlyTheCleanChainIsIndexable(array $query, bool $indexable): void
    {
        self::assertSame($indexable, $this->parser->parse($query)->isIndexable());
    }

    public function testTheCleanBaseDropsEverythingNonIndexable(): void
    {
        $criteria = $this->parser->parse(['op' => 'buy', 'type' => 'villa', 'city' => 'tunis-ville', 'district' => 'tunis-lac-1', 'price_max' => '300000', 'sort' => 'price_asc', 'page' => '3', 'q' => 'x']);

        self::assertSame(['city' => 'tunis-ville', 'district' => 'tunis-lac-1', 'op' => 'buy', 'type' => 'villa'], $criteria->cleanBase()->canonicalQuery());
        self::assertTrue($criteria->cleanBase()->isIndexable());
        self::assertSame(['op' => 'buy'], $this->parser->parse(['op' => 'buy', 'city' => 'tunis-ville'])->cleanBase()->canonicalQuery());
        self::assertSame([], $this->parser->parse(['type' => 'villa'])->cleanBase()->canonicalQuery());
    }

    public function testReferenceIsNormalisedAndStrict(): void
    {
        self::assertSame('EM-2026-000123', $this->parser->parse(['ref' => ' em-2026-000123 '])->reference);
        foreach (['EM-2026-00012', 'EM-2026-0001234', 'EM-26-000123', "EM-2026-000123\n%", 'EM-2026-000123%'] as $bad) {
            self::assertNull($this->parser->parse(['ref' => $bad])->reference, $bad);
        }
    }

    public function testNeverThrowsOnHostileInput(): void
    {
        $hostile = ["\0", str_repeat('é', 10_000), '%', '_', '\\', "'", '"', ');--', '1e999', '-1e999', 'NaN', '𝒳', "\u{202E}abc", '${7*7}', '../../etc/passwd'];
        foreach (['op', 'type', 'city', 'district', 'region', 'price_min', 'price_max', 'area_min', 'area_max', 'rooms', 'bedrooms', 'bathrooms', 'since', 'new', 'q', 'ref', 'sort', 'page', 'per_page', 'view', 'bbox'] as $name) {
            foreach ($hostile as $value) {
                $criteria = $this->parser->parse([$name => $value]);
                self::assertInstanceOf(SearchCriteria::class, $criteria);
                self::assertDoesNotMatchRegularExpression('/[\\x00-\\x1f]/', $criteria->canonicalQueryString());
            }
        }
    }
}
