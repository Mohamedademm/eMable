<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use App\Identity\Domain\Organization;
use App\Property\Domain\Operation;

/**
 * Sitemaps (Lot 4.S, L4-l) : le XML est lu avec DOMDocument ; chaque URL du sitemap est ensuite REQUETEE (200, indexable, canonique = elle-meme).
 * Taille de fichier en test : 3 URL (config/packages/seo.yaml), pour verifier la pagination sans creer 5 001 annonces.
 */
final class SitemapTest extends SeoWebTestCase
{
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private function xpath(string $xml): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, \LIBXML_NONET), 'sitemap is well-formed XML');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', self::NS);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');

        return $xpath;
    }

    /** @return list<string> */
    private function locs(string $xml): array
    {
        $locs = [];
        foreach ($this->xpath($xml)->query('//s:url/s:loc') ?: [] as $node) {
            \assert($node instanceof \DOMNode);
            $locs[] = $node->textContent;
        }

        return $locs;
    }

    public function testOnlyPublishedUnexpiredListingsAreListed(): void
    {
        $visible = $this->fixtures->listing(['title' => 'Visible un']);
        $hidden = [
            'draft' => $this->fixtures->listing(['status' => 'draft', 'title' => 'Brouillon secret']),
            'suspended' => $this->fixtures->listing(['status' => 'suspended', 'title' => 'Suspendue secrete']),
            'rejected' => $this->fixtures->listing(['status' => 'rejected', 'title' => 'Rejetee secrete']),
            'sold' => $this->fixtures->listing(['status' => 'sold', 'title' => 'Vendue ancienne']),
            'reserved' => $this->fixtures->listing(['status' => 'reserved', 'title' => 'Reservee ancienne']),
            // Statut encore "publiee" mais date de fin passee : la commande d'expiration n'a PAS tourne, le sitemap ne doit pas en dependre.
            'expired-not-swept' => $this->fixtures->listing(['title' => 'Perimee non balayee', 'expiresInDays' => -1, 'publishedDaysAgo' => 30]),
        ];

        $this->getPath('/sitemap/fr/listings-1.xml');

        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('application/xml', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $body = $this->body();
        $locs = $this->locs($body);
        self::assertSame([self::ORIGIN.'/fr/listings/'.$visible->getReference().'-visible-un'], $locs);
        foreach ($hidden as $label => $listing) {
            self::assertStringNotContainsString($listing->getReference(), $body, $label.' must not be in the sitemap');
        }
    }

    public function testLastmodIsTheRealUpdatedAt(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Avec date']);
        $this->connection->executeStatement("UPDATE listing SET updated_at = '2026-11-03 10:20:30' WHERE reference = ?", [$listing->getReference()]);

        $this->getPath('/sitemap/en/listings-1.xml');

        $lastmods = $this->xpath($this->body())->query('//s:url/s:lastmod');
        self::assertNotFalse($lastmods);
        self::assertSame(1, $lastmods->length);
        self::assertSame('2026-11-03', substr($lastmods->item(0)->textContent ?? '', 0, 10));
        self::assertSame('10:20:30', substr($lastmods->item(0)->textContent ?? '', 11, 8));
    }

    public function testHostHeaderDoesNotChangeAbsoluteUrls(): void
    {
        $this->fixtures->listing(['title' => 'Hote de confiance', 'photos' => 1]);
        // 127.0.0.1 est un hote ACCEPTE par trusted_hosts mais different de l'hote canonique : les URL doivent rester sur http://localhost.
        $headers = ['HTTP_HOST' => '127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'evil.example', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        foreach (['/sitemap.xml', '/sitemap/fr/listings-1.xml', '/sitemap/ar/pages-1.xml', '/robots.txt', '/fr', '/fr/listings?op=buy'] as $path) {
            $this->client->request('GET', $path, [], [], $headers);
            self::assertResponseStatusCodeSame(200, $path);
            $body = $this->body();
            self::assertStringNotContainsString('evil.example', $body, $path.' must not reflect the Host header');
            self::assertStringNotContainsString('127.0.0.1', $body, $path.' must not reflect the Host header');
            self::assertStringContainsString(self::ORIGIN, $body, $path);
        }

        // La fiche : canonique, hreflang, Open Graph et JSON-LD sont aussi sur l'hote de confiance.
        $this->getPath('/sitemap/fr/listings-1.xml');
        $page = $this->localPath($this->locs($this->body())[0]);
        $this->client->request('GET', $page, [], [], $headers);
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('evil.example', $this->body());
        self::assertStringStartsWith(self::ORIGIN.'/', (string) $this->canonical());
    }

    public function testIndexListsEveryFileAndPaginatesAtTheConfiguredSize(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce numero '.$i]);
        }

        $this->getPath('/sitemap.xml');

        self::assertResponseStatusCodeSame(200);
        $xml = $this->body();
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, \LIBXML_NONET));
        self::assertSame('sitemapindex', $document->documentElement?->localName);
        $locs = [];
        foreach ($this->xpath($xml)->query('//s:sitemap/s:loc') ?: [] as $node) {
            \assert($node instanceof \DOMNode);
            $locs[] = $node->textContent;
        }
        foreach (['fr', 'ar', 'en'] as $locale) {
            self::assertContains(self::ORIGIN.'/sitemap/'.$locale.'/listings-1.xml', $locs);
            self::assertContains(self::ORIGIN.'/sitemap/'.$locale.'/listings-2.xml', $locs, '4 listings, 3 per file: a second file');
            self::assertNotContains(self::ORIGIN.'/sitemap/'.$locale.'/listings-3.xml', $locs);
            self::assertContains(self::ORIGIN.'/sitemap/'.$locale.'/pages-1.xml', $locs);
        }

        $this->getPath('/sitemap/fr/listings-1.xml');
        self::assertCount(3, $this->locs($this->body()));
        $this->getPath('/sitemap/fr/listings-2.xml');
        self::assertCount(1, $this->locs($this->body()));
        $this->getPath('/sitemap/fr/listings-3.xml');
        self::assertResponseStatusCodeSame(404);
        $this->getPath('/sitemap/de/listings-1.xml');
        self::assertResponseStatusCodeSame(404);
        $this->getPath('/sitemap/fr/secrets-1.xml');
        self::assertResponseStatusCodeSame(404);
    }

    public function testEverySitemapUrlIsALiveIndexablePageWithReciprocalAlternates(): void
    {
        $this->fixtures->listing(['title' => 'Appartement centre', 'city' => 'tunis-ville', 'type' => 'apartment']);
        $this->fixtures->listing(['title' => 'Location centre', 'city' => 'tunis-ville', 'type' => 'villa', 'operation' => Operation::Rent]);
        $organization = $this->createOrganization('agence-sitemap');
        $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = true WHERE id = ?', [$organization->getId()->toRfc4122()]);
        $this->fixtures->listing(['title' => 'Annonce agence', 'city' => 'ariana-ville', 'organization' => $this->em->getReference(Organization::class, $organization->getId())]);

        $urls = [];
        foreach (['fr', 'ar', 'en'] as $locale) {
            foreach (['pages', 'cities', 'agencies', 'listings'] as $section) {
                // Les fichiers sont lus jusqu'au premier 404 (taille de fichier de test : 3 URL).
                for ($page = 1; $page < 20; ++$page) {
                    $this->getPath('/sitemap/'.$locale.'/'.$section.'-'.$page.'.xml');
                    if (404 === $this->client->getResponse()->getStatusCode()) {
                        break;
                    }
                    self::assertResponseStatusCodeSame(200, $locale.' '.$section);
                    $xpath = $this->xpath($this->body());
                    foreach ($xpath->query('//s:url') ?: [] as $url) {
                        \assert($url instanceof \DOMNode);
                        $loc = $xpath->evaluate('string(s:loc)', $url);
                        $alternates = [];
                        foreach ($xpath->query('x:link[@rel="alternate"]', $url) ?: [] as $link) {
                            \assert($link instanceof \DOMElement);
                            $alternates[$link->getAttribute('hreflang')] = $link->getAttribute('href');
                        }
                        self::assertSame(['fr', 'ar', 'en', 'x-default'], array_keys($alternates), $loc);
                        self::assertContains($loc, $alternates, 'the page is among its own alternates: '.$loc);
                        self::assertSame($alternates['fr'], $alternates['x-default']);
                        $urls[$loc] = $alternates;
                    }
                }
            }
        }

        // Au moins : accueil, 2 catalogues d'operation, catalogues op+type, villes, villes+type, agence, 3 fiches (x 3 langues).
        self::assertGreaterThanOrEqual(3 * (1 + 2 + 2 + 2 + 3 + 1 + 3), \count($urls));
        foreach ($urls as $loc => $alternates) {
            // Reciprocite : chaque alternate liste le meme ensemble (A -> B implique B -> A).
            foreach ($alternates as $hreflang => $href) {
                self::assertArrayHasKey($href, $urls, $loc.' links to '.$hreflang.' which is not itself in the sitemap');
                self::assertSame($alternates, $urls[$href], 'reciprocal alternates for '.$href);
            }
            foreach (['/admin', '/account', '/my-listings', '/login', '/preview', 'map.json'] as $private) {
                self::assertStringNotContainsString($private, $loc);
            }
            // Chaque URL du sitemap est une page vivante, indexable, dont le canonique est elle-meme.
            $this->getPath($this->localPath($loc));
            self::assertResponseStatusCodeSame(200, $loc);
            self::assertSame($loc, $this->canonical(), $loc);
            self::assertSame([], $this->robotsMeta(), $loc.' is in the sitemap, so it must be indexable');
        }
    }

    public function testAgenciesWithoutProfileOrWithoutListingsAreNotListed(): void
    {
        $listed = $this->createOrganization('agence-listee');
        $silent = $this->createOrganization('agence-silencieuse');
        $empty = $this->createOrganization('agence-vide');
        foreach ([$listed, $empty] as $organization) {
            $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = true WHERE id = ?', [$organization->getId()->toRfc4122()]);
        }
        foreach ([$listed, $silent] as $organization) {
            $this->fixtures->listing(['organization' => $this->em->getReference(Organization::class, $organization->getId())]);
        }

        $this->getPath('/sitemap/fr/agencies-1.xml');

        self::assertSame([self::ORIGIN.'/fr/agencies/agence-listee'], $this->locs($this->body()));
    }

    public function testSitemapAndRobotsAreCacheableAndSetNoCookie(): void
    {
        $this->getPath('/sitemap/fr/pages-1.xml');
        $response = $this->client->getResponse();
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        self::assertNull($response->headers->get('X-Robots-Tag'));
    }
}
