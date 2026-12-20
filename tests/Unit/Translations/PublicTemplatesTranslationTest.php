<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translations;

use App\Tests\Unit\Translation\Support\TemplateText;
use App\Tests\Unit\Translation\Support\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lot 4.D : les pages publiques (catalogue, fiche, agence, ville, carte, accueil), le profil d'agence et l'ecran des
 * referentiels n'ont aucun texte visible en dur, aucun style/script en ligne (CSP stricte) et chaque cle citee existe
 * en francais, arabe et anglais. Le meme controle couvre les litteraux des controleurs publics (messages de la carte).
 */
final class PublicTemplatesTranslationTest extends TestCase
{
    /** @var list<string> */
    private const TEMPLATE_DIRS = [
        'templates/public',
        'templates/home',
        'templates/_seo',
        'templates/identity/organization_profile',
        'templates/admin/referentials',
    ];

    /** @var list<string> */
    private const PHP_PATHS = ['src/Controller/Public', 'src/Identity/Ui/Form/OrganizationProfileFormType.php'];

    /**
     * Prefixes construits par concatenation dans les gabarits : suffixes admis (les valeurs reellement rendues).
     *
     * @var array<string, list<string>>
     */
    private const DYNAMIC = [
        'public.filters.since_' => ['any', '1', '7', '30'],
        'public.filters.sort_' => ['relevance', 'newest', 'price_asc', 'price_desc', 'area_desc'],
        'public.filters.view_' => ['grid', 'list', 'map'],
        'public.city.range.' => ['sale', 'rent'],
        'wizard.operation.' => ['sale', 'rent'],
        'admin.refdata.kind.' => ['region', 'city', 'district', 'type', 'amenity'],
        'admin.refdata.status.' => ['all', 'active', 'inactive'],
        'admin.refdata.category.' => ['residential', 'land', 'commercial', 'professional'],
        'admin.refdata.field.code_hint_' => ['region', 'city', 'district', 'type', 'amenity'],
        'admin.refdata.field.name_' => ['fr', 'ar', 'en'],
        'admin.refdata.field.parent_' => ['city', 'district'],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function templateProvider(): iterable
    {
        $root = TranslationCatalog::projectRoot();
        foreach (self::TEMPLATE_DIRS as $dir) {
            foreach (self::files("$root/$dir", 'twig') as $file) {
                yield ltrim(str_replace([$root, '\\'], ['', '/'], $file), '/') => [$file];
            }
        }
    }

    public function testThePerimeterIsNotEmpty(): void
    {
        $names = array_keys(iterator_to_array(self::templateProvider()));
        self::assertContains('templates/public/listing/show.html.twig', $names);
        self::assertContains('templates/public/catalog/index.html.twig', $names);
        self::assertContains('templates/home/index.html.twig', $names);
        self::assertContains('templates/identity/organization_profile/edit.html.twig', $names);
        self::assertContains('templates/admin/referentials/_data/list.html.twig', $names);
    }

    #[DataProvider('templateProvider')]
    public function testNoVisibleTextIsHardcoded(string $file): void
    {
        $problems = TemplateText::hardcodedText((string) file_get_contents($file));

        self::assertSame([], $problems, "Texte visible en dur dans $file : utilisez une cle de traduction.\n- ".implode("\n- ", $problems));
    }

    #[DataProvider('templateProvider')]
    public function testNoInlineStyleScriptOrEventHandler(string $file): void
    {
        // Seule exception : le bloc JSON-LD (type non executable) PORTANT le nonce de la requete ; tout autre <script> en ligne echoue.
        $twig = preg_replace('#<script type="application/ld\+json" nonce="\{\{ csp_nonce\(\) \}\}">.*?</script>#s', '', (string) file_get_contents($file)) ?? '';
        $problems = TemplateText::inlineCode($twig);

        self::assertSame([], $problems, "Style ou script en ligne dans $file (CSP stricte) :\n- ".implode("\n- ", $problems));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function localeProvider(): iterable
    {
        foreach (TranslationCatalog::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('localeProvider')]
    public function testEveryCitedKeyExistsInTheLanguage(string $locale): void
    {
        $missing = [];
        foreach (self::citedKeys() as $key => $origin) {
            if (!TranslationCatalog::has('messages', $locale, $key)) {
                $missing[] = "$key (cite par $origin)";
            }
        }

        self::assertSame([], $missing, "Cles absentes de messages/$locale :\n- ".implode("\n- ", $missing));
    }

    public function testEveryDynamicPrefixIsKnown(): void
    {
        $unknown = [];
        foreach (self::citedPrefixes() as $prefix => $origin) {
            if (!isset(self::DYNAMIC[$prefix])) {
                $unknown[] = "$prefix (cite par $origin) : declarez ses suffixes dans DYNAMIC";
            }
        }

        self::assertSame([], $unknown);
    }

    #[DataProvider('localeProvider')]
    public function testEveryDynamicSuffixExistsInTheLanguage(string $locale): void
    {
        $used = array_keys(self::citedPrefixes());
        $missing = [];
        foreach (self::DYNAMIC as $prefix => $suffixes) {
            if (!\in_array($prefix, $used, true)) {
                continue;
            }
            foreach ($suffixes as $suffix) {
                if (!TranslationCatalog::has('messages', $locale, $prefix.$suffix)) {
                    $missing[] = $prefix.$suffix;
                }
            }
        }

        self::assertSame([], $missing, "Cles dynamiques absentes de messages/$locale :\n- ".implode("\n- ", $missing));
    }

    /**
     * @return array<string, string> cle => origine
     */
    private static function citedKeys(): array
    {
        $roots = TranslationCatalog::roots();
        $keys = [];
        foreach (self::literals() as [$literal, $origin]) {
            $segment = strstr($literal, '.', true);
            if (false !== $segment && \in_array($segment, $roots, true) && 1 === preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+$/', $literal) && !str_ends_with($literal, '_')) {
                $keys[$literal] ??= $origin;
            }
        }

        return $keys;
    }

    /**
     * @return array<string, string> prefixe => origine
     */
    private static function citedPrefixes(): array
    {
        $roots = TranslationCatalog::roots();
        $prefixes = [];
        foreach (self::literals() as [$literal, $origin]) {
            $segment = strstr($literal, '.', true);
            // admin.referentials.* (import des delegations, 3.D) est controle par AdminTemplatesNoHardcodedTextTest.
            if (false !== $segment && !str_starts_with($literal, 'admin.referentials.') && \in_array($segment, $roots, true) && 1 === preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*[._]$/', $literal)) {
                $prefixes[$literal] ??= $origin;
            }
        }

        return $prefixes;
    }

    /**
     * @return list<array{string, string}> [litteral, origine]
     */
    private static function literals(): array
    {
        static $cache = null;
        if (null !== $cache) {
            return $cache;
        }
        $root = TranslationCatalog::projectRoot();
        $out = [];
        foreach (self::templateProvider() as $name => [$file]) {
            foreach (TemplateText::twigLiterals((string) file_get_contents($file)) as $literal) {
                $out[] = [$literal, $name];
            }
        }
        foreach (self::PHP_PATHS as $path) {
            $files = is_file("$root/$path") ? ["$root/$path"] : self::files("$root/$path", 'php');
            foreach ($files as $file) {
                foreach (token_get_all((string) file_get_contents($file)) as $token) {
                    if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0] && "'" === $token[1][0]) {
                        $out[] = [stripslashes(substr($token[1], 1, -1)), ltrim(str_replace([$root, '\\'], ['', '/'], $file), '/')];
                    }
                }
            }
        }

        return $cache = $out;
    }

    /**
     * @return list<string>
     */
    private static function files(string $dir, string $extension): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $extension === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
