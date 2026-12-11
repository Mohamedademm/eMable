<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Garde-fou FR/AR/EN (cahier §7.4) : chaque domaine de traduction doit avoir exactement les memes cles
 * dans les trois langues, sans valeur vide. (debug:translation --only-missing sort 0 meme s'il manque une cle.).
 */
final class TranslationParityTest extends TestCase
{
    private const LOCALES = ['fr', 'ar', 'en'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function domainProvider(): iterable
    {
        foreach (['messages', 'security', 'validators'] as $domain) {
            yield $domain => [$domain];
        }
    }

    #[DataProvider('domainProvider')]
    public function testAllLocalesDefineTheSameKeys(string $domain): void
    {
        $keys = [];
        foreach (self::LOCALES as $locale) {
            $keys[$locale] = array_keys(self::load($domain, $locale));
            sort($keys[$locale]);
        }

        self::assertNotEmpty($keys['fr']);
        self::assertSame([], array_values(array_diff($keys['fr'], $keys['ar'])), "Cles de $domain presentes en fr mais absentes en ar.");
        self::assertSame([], array_values(array_diff($keys['ar'], $keys['fr'])), "Cles de $domain presentes en ar mais absentes en fr.");
        self::assertSame([], array_values(array_diff($keys['fr'], $keys['en'])), "Cles de $domain presentes en fr mais absentes en en.");
        self::assertSame([], array_values(array_diff($keys['en'], $keys['fr'])), "Cles de $domain presentes en en mais absentes en fr.");
    }

    #[DataProvider('domainProvider')]
    public function testNoTranslationIsEmpty(string $domain): void
    {
        foreach (self::LOCALES as $locale) {
            foreach (self::load($domain, $locale) as $key => $value) {
                self::assertNotSame('', trim($value), "$domain/$locale : valeur vide pour $key.");
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function load(string $domain, string $locale): array
    {
        $file = \dirname(__DIR__, 3)."/translations/$domain+intl-icu.$locale.yaml";
        self::assertFileExists($file);
        $data = Yaml::parseFile($file);
        self::assertIsArray($data);

        return self::flatten($data);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, string>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $flat = [];
        foreach ($data as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix.'.'.$key;
            if (\is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = (string) $value;
            }
        }

        return $flat;
    }
}
