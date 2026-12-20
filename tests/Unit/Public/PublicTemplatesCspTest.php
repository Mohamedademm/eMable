<?php

declare(strict_types=1);

namespace App\Tests\Unit\Public;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CSP stricte (L4-r) pour les gabarits et scripts du Lot 4.B : aucun style en ligne, aucun gestionnaire on*=, aucun javascript:, aucun
 * <script> sans nonce, aucun innerHTML/eval/Function dans le JavaScript, aucune adresse externe.
 */
final class PublicTemplatesCspTest extends TestCase
{
    private const TEMPLATE_DIRS = ['templates/public/listing', 'templates/public/agency', 'templates/public/city', 'templates/home', 'templates/identity/organization_profile'];
    private const SCRIPTS = ['assets/controllers/public_gallery_controller.js', 'assets/controllers/public_share_controller.js'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function templates(): iterable
    {
        $root = \dirname(__DIR__, 3);
        foreach (self::TEMPLATE_DIRS as $dir) {
            foreach (glob($root.'/'.$dir.'/*.twig') ?: [] as $file) {
                yield $dir.'/'.basename($file) => [$file];
            }
        }
    }

    #[DataProvider('templates')]
    public function testNoInlineStyleScriptOrHandler(string $file): void
    {
        $source = (string) file_get_contents($file);
        // Les commentaires Twig expliquent justement ce qui est interdit : on les retire avant l'analyse.
        $code = (string) preg_replace('/\{#.*?#\}/s', '', $source);

        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $code, 'style="" is forbidden');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $code);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $code, 'on*= handlers are forbidden');
        self::assertDoesNotMatchRegularExpression('/javascript\s*:/i', $code);
        self::assertDoesNotMatchRegularExpression('/\|\s*raw\b/', $code, '|raw would bypass escaping of user content');
        self::assertDoesNotMatchRegularExpression('#(?:href|src|action)\s*=\s*"https?://#i', $code, 'no external resource');
        self::assertDoesNotMatchRegularExpression('/(?:href|src)\s*=\s*"(?:mailto|tel):/i', $code, 'no direct contact link (L4-c)');
        preg_match_all('/<script\b[^>]*>/i', $code, $scripts);
        foreach ($scripts[0] as $tag) {
            self::assertStringContainsString('nonce=', $tag, 'every <script> carries the request nonce');
        }
    }

    public function testThereAreTemplatesToCheck(): void
    {
        self::assertGreaterThanOrEqual(5, iterator_count(new \ArrayIterator(iterator_to_array(self::templates()))));
    }

    public function testJavaScriptNeverBuildsMarkupFromData(): void
    {
        $root = \dirname(__DIR__, 3);
        foreach (self::SCRIPTS as $script) {
            // Les commentaires decrivent justement ce qui est interdit : on les retire avant l'analyse.
            $code = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', (string) file_get_contents($root.'/'.$script));
            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'http://', 'https://'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $code, $script.' must not use '.$forbidden);
            }
        }
    }
}
