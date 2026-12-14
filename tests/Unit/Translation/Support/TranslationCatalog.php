<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * Acces en lecture aux fichiers de traduction (translations/<domaine>+intl-icu.<langue>.yaml), a plat : "a.b.c" => texte.
 */
final class TranslationCatalog
{
    public const LOCALES = ['fr', 'ar', 'en'];

    public const DOMAINS = ['messages', 'security', 'validators'];

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    public static function projectRoot(): string
    {
        return \dirname(__DIR__, 4);
    }

    /**
     * @return array<string, string>
     */
    public static function flat(string $domain, string $locale): array
    {
        $file = self::projectRoot()."/translations/$domain+intl-icu.$locale.yaml";
        if (!isset(self::$cache[$file])) {
            if (!is_file($file)) {
                throw new \RuntimeException("Fichier de traduction absent : $file");
            }
            $data = Yaml::parseFile($file);
            if (!\is_array($data)) {
                throw new \RuntimeException("Fichier de traduction illisible : $file");
            }
            self::$cache[$file] = self::flatten($data);
        }

        return self::$cache[$file];
    }

    public static function has(string $domain, string $locale, string $key): bool
    {
        return isset(self::flat($domain, $locale)[$key]) && '' !== trim(self::flat($domain, $locale)[$key]);
    }

    /**
     * Premiers segments du domaine "messages" (admin, listing, email...) : seuls les litteraux qui commencent par l'un
     * d'eux sont consideres comme des cles de traduction (les noms de routes, formats de date et classes CSS n'en sont pas).
     *
     * @return list<string>
     */
    public static function roots(): array
    {
        $roots = [];
        foreach (array_keys(self::flat('messages', 'fr')) as $key) {
            $roots[strstr($key, '.', true) ?: $key] = true;
        }

        return array_map('strval', array_keys($roots));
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
