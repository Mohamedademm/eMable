<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

/**
 * Chaque page du parcours : s'affiche en fr / ar / en (sens de lecture, langue), sans cle de traduction brute
 * et sans style ou script en ligne (CSP stricte a nonce).
 */
final class PagesRenderingTest extends PropertyWebTestCase
{
    public function testEveryPageRendersInTheThreeLanguagesWithoutRawKeysOrInlineCode(): void
    {
        $id = $this->draftFor(self::ALICE);
        $this->actAs(self::ALICE);
        $paths = [
            '/my-listings',
            '/my-listings?status=draft',
            '/my-listings/new',
            '/my-listings/new/type?operation=sale&scope=me',
            '/my-listings/new/location?operation=sale&scope=me&type=apartment',
            '/my-listings/'.$id.'/edit/type',
            '/my-listings/'.$id.'/edit/location',
            '/my-listings/'.$id.'/edit/details',
            '/my-listings/'.$id.'/edit/description',
            '/my-listings/'.$id.'/edit/media',
            '/my-listings/'.$id.'/edit/contact',
            '/my-listings/'.$id.'/edit/review',
            '/my-listings/'.$id.'/preview',
        ];
        /** @var array<string, array<string, string>> $titles */
        $titles = [];
        foreach (['fr' => 'ltr', 'ar' => 'rtl', 'en' => 'ltr'] as $locale => $direction) {
            foreach ($paths as $path) {
                $url = '/'.$locale.$path;
                $this->get($url);
                self::assertSame(200, $this->httpStatus(), $url);
                $html = $this->body();
                self::assertMatchesRegularExpression('/<html[^>]*\blang="'.$locale.'"/', $html, $url);
                self::assertMatchesRegularExpression('/<html[^>]*\bdir="'.$direction.'"/', $html, $url);
                self::assertSame([], self::untranslatedKeys($html), $url.' : cles non traduites');
                self::assertDoesNotMatchRegularExpression('/<[a-z][^>]*\sstyle\s*=/i', $html, $url.' : style en ligne');
                self::assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+\s*=/i', $html, $url.' : gestionnaire en ligne');
                preg_match_all('/<script\b([^>]*)>/i', $html, $scripts);
                foreach ($scripts[1] as $attributes) {
                    self::assertMatchesRegularExpression('/\b(nonce|src)=/', $attributes, $url.' : script sans nonce ni src');
                }
                self::assertStringContainsString('noindex', $this->client->getCrawler()->filter('meta[name="robots"]')->attr('content') ?? '', $url.' : page privee non indexable');
                $titles[$path][$locale] = $this->client->getCrawler()->filter('h1')->first()->text();
            }
        }
        foreach ($titles as $path => $byLocale) {
            if (str_ends_with($path, '/preview')) {
                continue; // le titre de l'apercu est celui de l'annonce (contenu de l'utilisateur)
            }
            self::assertNotSame($byLocale['fr'] ?? '', $byLocale['ar'] ?? '', $path.' : titre arabe non traduit');
        }
    }

    public function testErrorsAndFlashMessagesAreTranslated(): void
    {
        $id = $this->draftFor(self::ALICE, null, ['photo' => false]);
        $this->actAs(self::ALICE);
        foreach (['fr', 'ar', 'en'] as $locale) {
            $page = $this->get('/'.$locale.'/my-listings/'.$id.'/edit/review');
            $token = $this->tokenIn($page, '#submit-form');
            $this->client->request('POST', '/'.$locale.'/my-listings/'.$id.'/submit', ['_token' => $token]);
            self::assertSame(422, $this->httpStatus(), $locale);
            self::assertSame([], self::untranslatedKeys($this->body()), $locale);
            self::assertCount(1, $this->client->getCrawler()->filter('li[data-missing="media"]'), $locale);
            $this->client->request('POST', '/'.$locale.'/my-listings/'.$id.'/edit/description', ['description_form' => ['_token' => 'forge']]);
            self::assertSame(422, $this->httpStatus(), $locale);
            self::assertSame([], self::untranslatedKeys($this->body()), $locale);
        }
    }
}
