<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use App\Tests\Unit\Translation\Support\CitedKeys;
use App\Tests\Unit\Translation\Support\TemplateText;
use App\Tests\Unit\Translation\Support\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lot 3.D : aucun texte visible en dur dans les gabarits du back-office, et aucune cle citee absente d'une des trois langues.
 *
 * Perimetre : templates/admin/**, templates/notification/**, templates/email/moderation/** (les gabarits partages du site, ex.
 * templates/identity/_flashes, sont couverts par le controle de parite TranslationParityTest). Le meme controle des cles est
 * disponible en ligne de commande : php tests/Unit/Translation/check-cited-keys.php
 */
final class AdminTemplatesNoHardcodedTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function templateProvider(): iterable
    {
        $root = TranslationCatalog::projectRoot();
        foreach (CitedKeys::TEMPLATE_DIRS as $dir) {
            foreach (self::twigFiles("$root/$dir") as $file) {
                yield ltrim(str_replace([$root, '\\'], ['', '/'], $file), '/') => [$file];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cspTemplateProvider(): iterable
    {
        // Les e-mails sont rendus hors navigateur (pas de CSP) : seuls les gabarits des pages sont controles.
        foreach (self::templateProvider() as $name => [$file]) {
            if (!str_contains($name, 'templates/email/') && !str_contains($name, '/email/')) {
                yield $name => [$file];
            }
        }
    }

    public function testThereAreTemplatesToCheck(): void
    {
        $names = array_keys(iterator_to_array(self::templateProvider()));
        self::assertGreaterThanOrEqual(15, \count($names), 'Le perimetre des gabarits controles est anormalement petit.');
        self::assertContains('templates/admin/moderation/review.html.twig', $names);
        self::assertContains('templates/notification/_list.html.twig', $names);
        self::assertContains('templates/email/moderation/decision.html.twig', $names);
    }

    #[DataProvider('templateProvider')]
    public function testNoVisibleTextIsHardcoded(string $file): void
    {
        $problems = TemplateText::hardcodedText((string) file_get_contents($file));

        self::assertSame([], $problems, "Texte visible en dur dans $file : utilisez une cle de traduction (|trans).\n- ".implode("\n- ", $problems));
    }

    #[DataProvider('cspTemplateProvider')]
    public function testNoInlineStyleOrScript(string $file): void
    {
        $problems = TemplateText::inlineCode((string) file_get_contents($file));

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
    public function testEveryCitedKeyExistsInEachLanguage(string $locale): void
    {
        $missing = [];
        foreach (CitedKeys::collect()['keys'] as $domain => $keys) {
            foreach ($keys as $key => $origins) {
                if (!TranslationCatalog::has($domain, $locale, $key)) {
                    $missing[] = \sprintf('%s/%s : %s (cite par %s)', $domain, $locale, $key, $origins[0]);
                }
            }
        }

        self::assertSame([], $missing, "Cles citees et absentes en $locale :\n- ".implode("\n- ", $missing));
    }

    public function testTheInventoryOfCitedKeysIsNotEmptyAndCoversEveryKindOfCitation(): void
    {
        $cited = CitedKeys::collect();
        $messages = $cited['keys']['messages'];

        self::assertGreaterThan(300, \count($messages));
        self::assertArrayHasKey('admin.nav.audit', $messages, 'navigation (src/Admin)');
        self::assertArrayHasKey('admin.users.error.last_super_admin', $messages, 'code d\'erreur metier');
        self::assertArrayHasKey('admin.users.flash.suspended', $messages, 'message flash');
        self::assertArrayHasKey('admin.moderation.flash.reject', $messages, 'prefixe dynamique du code PHP');
        self::assertArrayHasKey('admin.referentials.error.row.blank_line', $messages, 'code d\'erreur du CSV');
        self::assertArrayHasKey('admin.settings.key.quota.draft_write_per_hour', $messages, 'catalogue des parametres');
        self::assertArrayHasKey('account.close.last_super_admin', $messages, 'flash hors src/Admin');
        self::assertArrayHasKey('property.moderation.reason_length', $messages, 'erreur du service de moderation');
        self::assertArrayHasKey('notification.listing.rejected', $messages, 'type de notification');
        self::assertArrayHasKey('email.moderation.suspended.intro', $messages, 'e-mail de decision');
        self::assertArrayHasKey('auth.account_suspended', $cited['keys']['security'], 'domaine security');
    }

    public function testEveryDynamicKeyPrefixIsKnown(): void
    {
        $unexpanded = CitedKeys::collect()['unexpanded'];

        self::assertSame([], array_keys($unexpanded), 'Prefixe de cle dynamique inconnu : ajoutez-le a CitedKeys::expand() pour que ses traductions soient controlees.');
    }

    /**
     * @return list<string>
     */
    private static function twigFiles(string $dir): array
    {
        $files = [];
        if (!is_dir($dir)) {
            return $files;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && 'twig' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
