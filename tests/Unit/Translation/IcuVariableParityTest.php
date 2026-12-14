<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use App\Tests\Unit\Translation\Support\IcuMessage;
use App\Tests\Unit\Translation\Support\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parite stricte des variables ICU entre fr, ar et en (une variable absente d'une langue serait affichee en clair ou perdue),
 * syntaxe ICU valide, et regles de pluriel : fr/en = one + other ; ar = zero + one + two + few + many + other (6 categories CLDR,
 * "=0" accepte a la place de "zero"). Complete TranslationParityTest (qui ne compare que les cles).
 */
final class IcuVariableParityTest extends TestCase
{
    private const ARABIC_CATEGORIES = ['zero', 'one', 'two', 'few', 'many', 'other'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function domainProvider(): iterable
    {
        foreach (TranslationCatalog::DOMAINS as $domain) {
            yield $domain => [$domain];
        }
    }

    #[DataProvider('domainProvider')]
    public function testEveryMessageUsesTheSameVariablesInTheThreeLanguages(string $domain): void
    {
        $fr = TranslationCatalog::flat($domain, 'fr');
        $mismatches = [];
        foreach ($fr as $key => $message) {
            $expected = IcuMessage::parse($message)->arguments();
            foreach (['ar', 'en'] as $locale) {
                $other = TranslationCatalog::flat($domain, $locale)[$key] ?? null;
                if (null === $other) {
                    continue; // cle manquante : signalee par TranslationParityTest
                }
                $actual = IcuMessage::parse($other)->arguments();
                if ($expected !== $actual) {
                    $mismatches[] = \sprintf('%s/%s : %s a {%s} en fr mais {%s} en %s', $domain, $locale, $key, implode(', ', $expected), implode(', ', $actual), $locale);
                }
            }
        }

        self::assertSame([], $mismatches, "Variables ICU differentes entre langues :\n- ".implode("\n- ", $mismatches));
    }

    #[DataProvider('domainProvider')]
    public function testEveryMessageIsValidIcu(string $domain): void
    {
        $errors = [];
        foreach (TranslationCatalog::LOCALES as $locale) {
            foreach (TranslationCatalog::flat($domain, $locale) as $key => $message) {
                foreach (IcuMessage::parse($message)->errors() as $error) {
                    $errors[] = "$domain/$locale : $key : $error";
                }
                if (class_exists(\MessageFormatter::class) && false === @\MessageFormatter::formatMessage($locale, $message, self::sampleArguments(IcuMessage::parse($message)))) {
                    $errors[] = "$domain/$locale : $key : refuse par ICU (".intl_get_error_message().')';
                }
            }
        }

        self::assertSame([], $errors, "Messages ICU invalides :\n- ".implode("\n- ", $errors));
    }

    #[DataProvider('domainProvider')]
    public function testPluralsDeclareTheCategoriesOfTheirLanguage(string $domain): void
    {
        $errors = [];
        foreach (TranslationCatalog::LOCALES as $locale) {
            foreach (TranslationCatalog::flat($domain, $locale) as $key => $message) {
                foreach (IcuMessage::parse($message)->branches() as $branch) {
                    if ('plural' !== $branch['type']) {
                        continue;
                    }
                    $selectors = $branch['selectors'];
                    $required = 'ar' === $locale ? self::ARABIC_CATEGORIES : ['one', 'other'];
                    foreach ($required as $category) {
                        $present = \in_array($category, $selectors, true) || ('zero' === $category && \in_array('=0', $selectors, true));
                        if (!$present) {
                            $errors[] = "$domain/$locale : $key : pluriel de {{$branch['arg']}} sans la categorie \"$category\"";
                        }
                    }
                }
            }
        }

        self::assertSame([], $errors, "Pluriels incomplets :\n- ".implode("\n- ", $errors));
    }

    public function testArabicPluralsFormatForEveryCountWithoutLeavingAPlaceholder(): void
    {
        if (!class_exists(\MessageFormatter::class)) {
            self::markTestSkipped('ext-intl absente.');
        }
        $checked = 0;
        foreach (TranslationCatalog::flat('messages', 'ar') as $key => $message) {
            $parsed = IcuMessage::parse($message);
            $plurals = array_filter($parsed->branches(), static fn (array $b): bool => 'plural' === $b['type']);
            if ([] === $plurals) {
                continue;
            }
            foreach ([0, 1, 2, 3, 10, 11, 99, 100, 101, 102] as $count) {
                $formatted = \MessageFormatter::formatMessage('ar', $message, self::sampleArguments($parsed, $count));
                self::assertIsString($formatted, "$key (n=$count)");
                self::assertNotSame('', trim($formatted), "$key (n=$count) : texte vide");
                self::assertStringNotContainsString('{', $formatted, "$key (n=$count) : variable non remplacee");
                self::assertStringNotContainsString('#', $formatted, "$key (n=$count) : # non remplace");
            }
            ++$checked;
        }

        self::assertGreaterThan(7, $checked, 'Peu de pluriels arabes controles : le test ne verifie plus rien.');
    }

    /**
     * @return array<string, int|string> valeurs d'exemple : entier pour les arguments numeriques, texte sinon
     */
    private static function sampleArguments(IcuMessage $parsed, int $count = 3): array
    {
        $arguments = [];
        foreach ($parsed->arguments() as $name) {
            $arguments[$name] = \in_array($name, $parsed->numericArguments(), true) ? $count : 'x';
        }

        return $arguments;
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function parserProvider(): iterable
    {
        yield 'sans argument' => ['Bonjour', [], []];
        yield 'argument simple' => ['Page {page} sur {pages}', ['page', 'pages'], []];
        yield 'pluriel avec argument imbrique' => ['{count, plural, =0 {Rien} one {# sur {max}} other {# sur {max}}}', ['count', 'max'], ['plural']];
        yield 'style number' => ['{n, number} TND', ['n'], []];
        yield 'select imbrique dans un pluriel' => ['{n, plural, one {{g, select, f {elle} other {il}}} other {eux}}', ['g', 'n'], ['plural', 'select']];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $types
     */
    #[DataProvider('parserProvider')]
    public function testTheParserReadsArgumentsAndBlocks(string $message, array $arguments, array $types): void
    {
        $parsed = IcuMessage::parse($message);

        self::assertSame([], $parsed->errors());
        self::assertSame($arguments, $parsed->arguments());
        $found = array_map(static fn (array $b): string => $b['type'], $parsed->branches());
        sort($found);
        sort($types);
        self::assertSame($types, $found);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'pluriel sans other' => ['{n, plural, one {a}}'];
        yield 'accolade non fermee' => ['Bonjour {nom'];
        yield 'accolade en trop' => ['Bonjour }'];
        yield 'apostrophe ASCII devant accolade' => ["L'{x}"];
        yield 'branche non fermee' => ['{n, plural, one {a other {b}}'];
    }

    #[DataProvider('invalidProvider')]
    public function testTheParserReportsInvalidMessages(string $message): void
    {
        self::assertNotSame([], IcuMessage::parse($message)->errors(), $message);
    }
}
