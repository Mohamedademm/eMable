<?php

declare(strict_types=1);

namespace App\Tests\Unit\Map;

use PHPUnit\Framework\TestCase;

/**
 * Regles de securite du JavaScript de la carte (L4-r) : pas d'eval, pas d'innerHTML ni de HTML construit avec des donnees, pas de style en ligne,
 * JSON lu apres response.ok et verification du type.
 */
final class PublicMapControllerSourceTest extends TestCase
{
    private static function source(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3).'/assets/controllers/public_map_controller.js');
    }

    /** Code sans les commentaires (les regles portent sur ce qui s'execute). */
    private static function code(): string
    {
        $source = self::source();
        $source = (string) preg_replace('~/\*.*?\*/~s', '', $source);

        return (string) preg_replace('~^\s*//.*$~m', '', $source);
    }

    public function testNoDangerousSinks(): void
    {
        $code = self::code();
        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', 'setAttribute(\'style\'', 'setAttribute("style"', 'cssText', 'javascript:', 'srcdoc', 'dangerouslySetInnerHTML'] as $sink) {
            self::assertStringNotContainsString($sink, $code, 'The map controller never uses '.$sink);
        }
        // divIcon : le contenu est un ELEMENT du DOM (textContent), jamais une chaine HTML.
        self::assertStringContainsString('hidden.textContent', $code);
        self::assertStringContainsString('visible.textContent', $code);
        self::assertStringContainsString('link.textContent = item.title', $code);
    }

    public function testJsonIsReadOnlyAfterOkAndContentTypeCheck(): void
    {
        $code = self::code();
        $ok = strpos($code, '!response.ok');
        $type = strpos($code, 'application\/json');
        $read = strpos($code, 'response.json()');
        self::assertNotFalse($ok);
        self::assertNotFalse($type);
        self::assertNotFalse($read);
        self::assertLessThan($read, $ok, 'response.ok is checked before the body is parsed');
        self::assertLessThan($read, $type, 'The Content-Type is checked before the body is parsed');
    }

    public function testLinksFromDataAreLocalPathsOnly(): void
    {
        $code = self::code();
        self::assertStringContainsString('isLocalPath(item.url)', $code);
        self::assertStringContainsString("value.startsWith('/') && !value.startsWith('//')", $code);
    }

    public function testReducedMotionIsHonouredAndNothingLoadsFromAnotherOrigin(): void
    {
        $code = self::code();
        self::assertStringContainsString('prefers-reduced-motion: reduce', $code);
        self::assertStringContainsString('animate: motion', $code);
        self::assertStringNotContainsString('XMLHttpRequest', $code);
        self::assertSame(1, substr_count($code, 'fetch('), 'A single network call: map.json');
        self::assertStringContainsString("credentials: 'same-origin'", $code);
    }
}
