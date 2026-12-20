<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Search\Domain\SearchResult;
use App\Search\Infrastructure\LikeEscaper;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Plein texte unique 'simple' + unaccent + normalisation arabe (decision du commanditaire du 2026-12-20), requete par websearch_to_tsquery
 * avec saisie LIEE ; jamais de SQL concatene.
 */
final class FullTextSearchTest extends SearchDatabaseTestCase
{
    public function testAccentsAndArabicDiacriticsAreNormalised(): void
    {
        $tunis = $this->fixtures->listing(['title' => 'Appartement lumineux a Tunis', 'description' => 'Proche de tout.']);
        $arabic = $this->fixtures->listing(['title' => 'شقة للبيع', 'description' => 'قريبة من كل شيء']);
        $diacritics = $this->fixtures->listing(['title' => 'شَقَّةٌ مفروشة', 'description' => 'جميلة']);
        $alef = $this->fixtures->listing(['title' => 'أحمد إبراهيم يعرض فيلا', 'description' => 'آمنة']);
        $accented = $this->fixtures->listing(['title' => 'Résidence Élégante à Hammamet', 'description' => 'Jardin']);

        // « Tunis » et « tûnis » (et la casse) trouvent la meme annonce.
        self::assertContains($tunis->getReference(), $this->references(['q' => 'Tunis']));
        self::assertContains($tunis->getReference(), $this->references(['q' => 'tûnis']));
        self::assertContains($tunis->getReference(), $this->references(['q' => 'TÛNIS']));
        // « شقة » trouve « شَقَّة » et inversement (diacritiques retires aux deux bouts).
        $plain = $this->references(['q' => 'شقة']);
        self::assertContains($arabic->getReference(), $plain);
        self::assertContains($diacritics->getReference(), $plain);
        self::assertContains($arabic->getReference(), $this->references(['q' => 'شَقَّة']));
        self::assertContains($diacritics->getReference(), $this->references(['q' => 'شَقَّةٌ']));
        // Variantes d'alef : أ إ آ -> ا.
        self::assertContains($alef->getReference(), $this->references(['q' => 'احمد']));
        self::assertContains($alef->getReference(), $this->references(['q' => 'ابراهيم']));
        self::assertContains($alef->getReference(), $this->references(['q' => 'امنه']));
        // Francais accentue cherche sans accent et inversement.
        self::assertContains($accented->getReference(), $this->references(['q' => 'residence elegante']));
        self::assertContains($accented->getReference(), $this->references(['q' => 'Résidence Élégante']));
        // Ce qui ne correspond pas n'est pas renvoye.
        self::assertSame([], $this->references(['q' => 'introuvablexyz']));
    }

    public function testPlaceNamesInAllThreeLanguagesAndTypeNamesAreSearchable(): void
    {
        $sfax = $this->fixtures->listing(['title' => 'Bien rare', 'city' => 'sfax-ville', 'type' => 'villa']);
        $lac = $this->fixtures->listing(['title' => 'Bel espace', 'city' => 'tunis-ville', 'district' => 'tunis-lac-1']);

        self::assertContains($sfax->getReference(), $this->references(['q' => 'sfax']));
        self::assertContains($sfax->getReference(), $this->references(['q' => 'صفاقس']));
        self::assertContains($lac->getReference(), $this->references(['q' => 'البحيرة']));
        self::assertContains($lac->getReference(), $this->references(['q' => 'lac tunis']));
        self::assertContains($sfax->getReference(), $this->references(['q' => 'villa']));
        self::assertNotContains($lac->getReference(), $this->references(['q' => 'sfax']));
    }

    public function testTheReferenceIsPartOfTheTextAndMovingTheBienReindexes(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Annonce banale', 'city' => 'tunis-ville']);
        self::assertSame([], $this->references(['q' => 'sfax']));

        // Changer la ville du bien (hors referentiel) relance le trigger de ses annonces.
        $this->connection->executeStatement(
            'UPDATE property SET city_id = (SELECT id FROM city WHERE code = :code), district_id = NULL WHERE id = (SELECT property_id FROM listing WHERE reference = :reference)',
            ['code' => 'sfax-ville', 'reference' => $listing->getReference()],
        );

        self::assertSame([$listing->getReference()], $this->references(['q' => 'sfax']));
        self::assertSame([], $this->references(['q' => 'tunis']));
        // La reference fait partie du texte indexe (les chiffres du numero sont trouves).
        $number = substr($listing->getReference(), -6);
        self::assertSame([$listing->getReference()], $this->references(['q' => $number]));
    }

    public function testRelevancePutsTitleMatchesFirstAndOrderIsDeterministic(): void
    {
        $inDescription = $this->fixtures->listing(['title' => 'Annonce', 'description' => 'Un joli jardin arbore.', 'publishedDaysAgo' => 1]);
        $inTitle = $this->fixtures->listing(['title' => 'Maison avec jardin', 'description' => 'Au calme.', 'publishedDaysAgo' => 5]);

        $first = $this->references(['q' => 'jardin']);
        self::assertSame([$inTitle->getReference(), $inDescription->getReference()], $first);
        self::assertSame($first, $this->references(['q' => 'jardin']), 'Same query, same order');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileText(): iterable
    {
        foreach (['%', '_', '\\', '\\%', "'", '"', "''", ');--', '); DROP TABLE listing;--', "a' OR '1'='1", ':q', '?', '&|!():*', '<->', '& | !', "'a' & !", '((((', '))))', '!', ':*', 'a:*', '"unterminated', '-', '- -', 'or or or', "\x01\x02\x03", '𝒳𝒴', 'شَقَّة" or -', '{{7*7}}', '${jndi:ldap://x}'] as $text) {
            yield 'text '.bin2hex($text) => [$text];
        }
        yield 'five thousand chars' => [str_repeat('appartement à vendre ', 250)];
        yield 'five thousand wildcards' => [str_repeat('%_', 2500)];
    }

    #[DataProvider('hostileText')]
    public function testHostileInputNeverFailsAndNeverLeaksSqlDetails(string $text): void
    {
        $this->fixtures->listing(['title' => 'Annonce de reference']);

        $result = $this->search->search($this->criteria(['q' => $text]), 'fr');
        self::assertInstanceOf(SearchResult::class, $result);
        // Les autres points d'entree textuels ne plantent pas non plus.
        self::assertLessThanOrEqual(8, \count($this->search->suggest($text, 'fr')));
        self::assertNull($this->query->findByReference($text, 'fr'));
        self::assertNull($this->query->visibility($text));
        self::assertSame([], $this->similar->forReference($text, 'fr'));
        // La table est intacte.
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing'));
    }

    public function testLikeWildcardsInUserInputAreEscaped(): void
    {
        $this->fixtures->listing(['city' => 'tunis-ville']);

        // Sans echappement, « Tu_is » (un caractere quelconque) et « T% » trouveraient Tunis.
        self::assertSame([], $this->search->suggest('T%', 'fr'));
        self::assertSame([], $this->search->suggest('Tu_is', 'fr'));
        self::assertSame([], $this->search->suggest('%%', 'fr'));
        self::assertSame([], $this->search->suggest('__', 'fr'));
        self::assertSame([], $this->search->suggest('\\\\', 'fr'));
        self::assertSame([], $this->search->suggest('%unis', 'fr'));
        // La saisie legitime fonctionne : un nom, un prefixe, un mot du milieu, sans accent, en arabe, avec la casse.
        $codes = static fn (array $suggestions): array => array_map(static fn ($s) => $s->code, $suggestions);
        self::assertContains('tunis-ville', $codes($this->search->suggest('Tun', 'fr')));
        self::assertContains('tunis-ville', $codes($this->search->suggest('tûn', 'en')));
        self::assertContains('tunis-ville', $codes($this->search->suggest('تون', 'ar')));
        self::assertSame([], $this->search->suggest('T', 'fr'), 'One character is too short');
    }

    public function testLikeEscaperEscapesTheThreeMetaCharacters(): void
    {
        self::assertSame('a\\%b\\_c\\\\d', LikeEscaper::escape('a%b_c\\d'));
        self::assertSame('plain', LikeEscaper::escape('plain'));
    }

    public function testSuggestionsAreBoundedToEightAndOnlyPlacesWithPublishedListings(): void
    {
        foreach (['tunis-ville', 'ariana-ville', 'sfax-ville', 'sousse-ville', 'nabeul-ville', 'monastir-ville', 'bizerte-ville', 'carthage', 'la-marsa', 'hammamet'] as $city) {
            $this->fixtures->listing(['city' => $city]);
        }
        $this->fixtures->listing(['city' => 'raoued', 'status' => 'draft']);

        $all = $this->search->suggest('a', 'fr');
        self::assertSame([], $all, 'Below two characters');
        $some = $this->search->suggest('ar', 'fr');
        self::assertLessThanOrEqual(8, \count($some));
        self::assertNotContains('raoued', array_map(static fn ($s) => $s->code, $this->search->suggest('raoued', 'fr')));
        self::assertLessThanOrEqual(8, \count($this->search->suggest('ville', 'fr', 100)));
    }

    public function testNoSqlIsConcatenatedInSearchModule(): void
    {
        $violations = [];
        $root = \dirname(__DIR__, 3);
        $files = array_merge(
            glob($root.'/src/Search/*/*.php') ?: [],
            glob($root.'/src/Search/*/*/*.php') ?: [],
            glob($root.'/src/Controller/Public/*.php') ?: [],
        );
        self::assertNotEmpty($files);
        $sql = '/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|FROM|JOIN|ORDER BY|LIMIT|OFFSET|LIKE|tsquery|ILIKE)\b/';

        foreach ($files as $file) {
            foreach (file($file) ?: [] as $number => $line) {
                $code = trim($line);
                if ('' === $code || str_starts_with($code, '*') || str_starts_with($code, '//') || str_starts_with($code, '/*')) {
                    continue;
                }
                if (1 !== preg_match($sql, $code)) {
                    continue;
                }
                // Interpolation dans une chaine : "... $x ..." ou "... {$x} ..." ; concatenation avec une variable ou un appel : '...' . $x ; sprintf/vsprintf.
                $interpolation = 1 === preg_match('/"[^"]*(\$[a-zA-Z_{]|\{\$)[^"]*"/', $code);
                $concatenation = 1 === preg_match('/[\'"]\s*\.\s*\$|\$[a-zA-Z_>\-\[\]\'"()]+\s*\.\s*[\'"]/', $code);
                $formatted = 1 === preg_match('/\b(v?sprintf|number_format|str_replace|strtr)\s*\(.*\b(SELECT|WHERE|FROM|JOIN)\b/', $code);
                if ($interpolation || $concatenation || $formatted) {
                    $violations[] = basename($file).':'.($number + 1).' '.$code;
                }
            }
        }

        self::assertSame([], $violations, "SQL must be built from constants with bound parameters only:\n".implode("\n", $violations));
    }
}
