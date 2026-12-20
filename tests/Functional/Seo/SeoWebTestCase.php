<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use App\Tests\Functional\Public\PublicWebTestCase;

/**
 * Base des tests SEO (Lot 4.S) : les balises sont lues par ANALYSE DU DOM (jamais par expression reguliere sur le HTML), et le corps complet
 * des reponses est verifie. Hote de confiance des tests : http://localhost (parametre app.canonical_host par defaut).
 */
abstract class SeoWebTestCase extends PublicWebTestCase
{
    protected const ORIGIN = 'http://localhost';

    /** @return list<string> contenus des balises <meta name="robots"> */
    protected function robotsMeta(): array
    {
        return $this->client->getCrawler()->filter('head meta[name="robots"]')->each(static fn ($node): string => (string) $node->attr('content'));
    }

    protected function canonical(): ?string
    {
        $nodes = $this->client->getCrawler()->filter('head link[rel="canonical"]');
        self::assertLessThanOrEqual(1, $nodes->count(), 'at most one canonical link');

        return 0 === $nodes->count() ? null : (string) $nodes->attr('href');
    }

    /** @return array<string, string> hreflang => href */
    protected function alternates(): array
    {
        $alternates = [];
        foreach ($this->client->getCrawler()->filter('head link[rel="alternate"][hreflang]') as $node) {
            \assert($node instanceof \DOMElement);
            $alternates[$node->getAttribute('hreflang')] = $node->getAttribute('href');
        }

        return $alternates;
    }

    /** @return list<mixed> blocs JSON-LD de la page, decodes (un bloc invalide fait echouer le test) */
    protected function jsonLd(): array
    {
        $blocks = [];
        foreach ($this->client->getCrawler()->filter('script[type="application/ld+json"]') as $node) {
            $blocks[] = json_decode($node->textContent, true, 32, \JSON_THROW_ON_ERROR);
        }

        return $blocks;
    }

    /** @return array<string, string> property|name => content des balises Open Graph et Twitter */
    protected function social(): array
    {
        $tags = [];
        foreach ($this->client->getCrawler()->filter('head meta[property^="og:"], head meta[name^="twitter:"]') as $node) {
            \assert($node instanceof \DOMElement);
            $key = $node->getAttribute('property') ?: $node->getAttribute('name');
            $tags[$key] ??= $node->getAttribute('content');
        }

        return $tags;
    }

    /** Chemin + requete d'une URL absolue de l'hote de confiance (echec si l'hote est autre). */
    protected function localPath(string $absolute): string
    {
        self::assertStringStartsWith(self::ORIGIN.'/', $absolute, 'every absolute URL is on the trusted host');

        return substr($absolute, \strlen(self::ORIGIN));
    }

    protected function getPath(string $pathAndQuery): void
    {
        $this->client->request('GET', $pathAndQuery);
    }
}
