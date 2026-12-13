<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Shell;

use PHPUnit\Framework\TestCase;

/**
 * L3-o : CSP stricte, SANS inline. Parcourt TOUS les gabarits de templates/admin (ceux de 3.A comme ceux de 3.C a venir) et
 * echoue sur un attribut `style`, un `<script>` sans nonce, un gestionnaire `on*=`, `javascript:` ou un `<style>` en ligne.
 */
final class AdminTemplatesCspTest extends TestCase
{
    public function testNoInlineStyleScriptOrHandlerInAdminTemplates(): void
    {
        $root = \dirname(__DIR__, 4).'/templates/admin';
        self::assertDirectoryExists($root);

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            ++$count;
            $source = (string) file_get_contents($file->getPathname());
            // Les commentaires Twig ({# ... #}) ne sont jamais rendus.
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
            $name = substr($file->getPathname(), \strlen($root) + 1);

            self::assertSame(0, preg_match('/\sstyle\s*=/i', $source), $name.' : attribut style');
            self::assertSame(0, preg_match('/<style\b/i', $source), $name.' : balise style');
            self::assertSame(0, preg_match('/\son[a-z]+\s*=/i', $source), $name.' : gestionnaire on*=');
            self::assertSame(0, preg_match('/javascript\s*:/i', $source), $name.' : javascript:');
            foreach (preg_match_all('/<script\b[^>]*>/i', $source, $scripts) ? $scripts[0] : [] as $tag) {
                self::assertStringContainsString('nonce=', $tag, $name.' : <script> sans nonce');
            }
            // Aucun filtre « raw » : toute valeur affichee est echappee.
            self::assertSame(0, preg_match('/\|\s*raw\b/', $source), $name.' : filtre raw');
        }

        self::assertGreaterThan(0, $count);
    }
}
