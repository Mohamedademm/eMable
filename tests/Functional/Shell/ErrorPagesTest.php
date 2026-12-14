<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shell;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Pages d'erreur 403 / 404 / autres erreurs (3.D) : traduites fr/ar/en (langue du prefixe d'URL), arabe en RTL, lien de
 * retour vers l'accueil de la langue, aucune information technique, aucun style ni script en ligne.
 */
final class ErrorPagesTest extends KernelTestCase
{
    /** @return iterable<string, array{string, int, string, string, string}> */
    public static function pages(): iterable
    {
        foreach (['fr' => 'ltr', 'ar' => 'rtl', 'en' => 'ltr'] as $lang => $dir) {
            yield $lang.' 403' => ['error403', 403, $lang, $dir, 'forbidden'];
            yield $lang.' 404' => ['error404', 404, $lang, $dir, 'not_found'];
            yield $lang.' 500' => ['error', 500, $lang, $dir, 'server'];
            yield $lang.' 410' => ['error', 410, $lang, $dir, 'other'];
        }
    }

    #[DataProvider('pages')]
    public function testTheErrorPageIsTranslatedStyledAndFreeOfTechnicalDetails(string $template, int $status, string $lang, string $dir, string $kind): void
    {
        self::bootKernel();
        $request = Request::create('/'.$lang.'/secret/'.bin2hex('internal-path'));
        $request->setLocale('fr');
        self::getContainer()->get(RequestStack::class)->push($request);
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $html = self::getContainer()->get(Environment::class)->render('@Twig/Exception/'.$template.'.html.twig', [
            'status_code' => $status,
            'status_text' => 'Boom',
            'exception' => new \RuntimeException('SECRET-EXCEPTION-MESSAGE in /var/www/vendor/x.php'),
        ]);

        self::assertStringContainsString('<html lang="'.$lang.'" dir="'.$dir.'">', $html);
        self::assertStringContainsString('>'.$translator->trans('http_error.'.$kind.'.title', [], 'messages', $lang).'</h1>', $html);
        self::assertStringContainsString($translator->trans('http_error.'.$kind.'.text', [], 'messages', $lang), $html);
        self::assertStringContainsString($translator->trans('http_error.code', ['code' => $status], 'messages', $lang), $html);
        self::assertMatchesRegularExpression('#<a class="btn btn--primary" href="/'.$lang.'">'.preg_quote($translator->trans('http_error.home', [], 'messages', $lang), '#').'</a>#u', $html);
        self::assertStringContainsString('styles/app', $html, 'feuille de style liee (pas de style en ligne)');
        foreach (['SECRET-EXCEPTION-MESSAGE', 'RuntimeException', 'vendor', 'internal-path', 'Stack trace', 'Symfony'] as $leak) {
            self::assertStringNotContainsString($leak, $html, 'aucune information technique : '.$leak);
        }
        self::assertDoesNotMatchRegularExpression('/\sstyle=|<style|\son[a-z]+=/i', $html);
        self::assertStringNotContainsString('http_error.', $html, 'aucune cle de traduction brute');
    }
}
