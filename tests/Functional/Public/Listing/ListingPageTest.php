<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\Listing;

use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Tests\Functional\Public\PublicWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fiche publique d'une annonce (Lot 4.B, L4-b / L4-c / L4-i) : le CORPS des reponses est lu (HTML complet), pas seulement le code HTTP.
 */
final class ListingPageTest extends PublicWebTestCase
{
    private function reference(Listing $listing): string
    {
        return $listing->getReference();
    }

    /** Chemin canonique de la fiche (cle d'URL = reference + slug du titre). */
    private function pathOf(string $reference, string $slug = ''): string
    {
        return '/fr/listings/'.$reference.('' === $slug ? '' : '-'.$slug);
    }

    public function testHiddenAddressAndContactNeverAppearInTheBody(): void
    {
        foreach ([true, false] as $hide) {
            $listing = $this->fixtures->listing([
                'title' => 'Villa discrete',
                'lat' => '36.806512', 'lng' => '10.181234', 'hideAddress' => $hide,
                'addressLine' => 'Rue Secrete 12 Residence Zebda',
                'contactName' => 'Zebda Contact', 'contactPhone' => '+21699887766', 'contactEmail' => 'zebda-contact@example.test',
                'photos' => 1,
            ]);
            $this->get($this->pathOf($this->reference($listing), 'villa-discrete'));

            self::assertResponseStatusCodeSame(200, 'hideExactAddress='.var_export($hide, true));
            $body = $this->body();
            foreach (['Rue Secrete', 'Residence Zebda', '36.806512', '10.181234', '806512', '181234', 'Zebda', '21699887766', '99887766', 'zebda-contact@example.test', 'mailto:', 'tel:'] as $secret) {
                self::assertStringNotContainsString($secret, $body, '"'.$secret.'" must not be published (hideExactAddress='.var_export($hide, true).')');
            }
            // Zone arrondie a 0,01 degre (~1 km), jamais un point : les valeurs publiees sont celles de la zone.
            self::assertSelectorExists('#listing-area[data-latitude="36.81"][data-longitude="10.18"]');
            // Contact : etat "bientot disponible", jamais un lien direct.
            self::assertSelectorExists('#listing-contact[disabled]');
            self::assertSelectorNotExists('a[href^="mailto:"], a[href^="tel:"]');
        }
    }

    public function testPublishedListingIsServedWithItsFactsAndPrivateNoCacheHeaders(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Appartement S+2 Lac', 'district' => 'tunis-lac-1', 'amenities' => ['pool'], 'photos' => 2, 'area' => 120, 'rooms' => 4]);
        $this->get($this->pathOf($this->reference($listing), 'appartement-s-2-lac'));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('h1', 'Appartement S+2 Lac');
        self::assertCount(1, $this->client->getCrawler()->filter('h1'));
        self::assertSelectorExists('#listing[data-reference="'.$this->reference($listing).'"]');
        self::assertSelectorCount(2, '#listing-gallery .gallery__thumbs li');
        self::assertSelectorExists('#listing-amenities');
        // Pas de cache partage, pas de cookie pour un visiteur anonyme.
        $response = $this->client->getResponse();
        self::assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        self::assertCount(0, $response->headers->getCookies());
        self::assertFalse($response->headers->has('Set-Cookie'));
        // Aucun script sans nonce, aucun style ni gestionnaire en ligne.
        self::assertStringNotContainsString(' style="', $this->body());
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $this->body());
    }

    public function testReservedListingIsServedWithABannerButGoneStatusesAre410(): void
    {
        $reserved = $this->fixtures->listing(['status' => 'reserved', 'title' => 'Bien reserve']);
        $this->get($this->pathOf($this->reference($reserved), 'bien-reserve'));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('#listing-reserved');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function goneProvider(): iterable
    {
        yield 'sold' => [['status' => 'sold']];
        yield 'rented' => [['status' => 'rented']];
        yield 'expired status' => [['status' => 'expired']];
        yield 'archived' => [['status' => 'archived']];
        yield 'published but past its end date (expiry command did not run)' => [['status' => 'published', 'expiresInDays' => -2, 'publishedDaysAgo' => 40]];
    }

    /**
     * @param array<string, mixed> $state
     */
    #[DataProvider('goneProvider')]
    public function testSoldExpiredAndArchivedGive410WithoutPriceOrPhotos(array $state): void
    {
        $gone = $this->fixtures->listing($state + ['title' => 'Villa Vendue Unique', 'price' => 987_654_000, 'photos' => 1, 'description' => 'Description confidentielle de la villa vendue']);
        $this->fixtures->listing(['title' => 'Villa Voisine Disponible', 'price' => 900_000_000, 'operation' => 'rented' === ($state['status'] ?? null) ? Operation::Rent : Operation::Sale]);
        $photoId = (string) $this->connection->fetchOne('SELECT m.id FROM listing_media m JOIN listing l ON l.id = m.listing_id WHERE l.reference = ?', [$this->reference($gone)]);
        self::assertNotSame('', $photoId);

        $this->get($this->pathOf($this->reference($gone), 'villa-vendue-unique'));

        self::assertResponseStatusCodeSame(410);
        $body = $this->body();
        self::assertStringNotContainsString('Villa Vendue Unique', $body);
        self::assertStringNotContainsString('confidentielle', $body);
        self::assertStringNotContainsString('987', $body);
        self::assertStringNotContainsString($photoId, $body);
        self::assertSelectorNotExists('#listing-price, #listing-gallery');
        self::assertSelectorExists('#listing-gone');
        self::assertSelectorExists('meta[name="robots"][content="noindex,follow"]');
        // Les annonces voisines disponibles sont proposees.
        self::assertStringContainsString('Villa Voisine Disponible', $body);
        // Meme resultat quel que soit le slug demande (la reference fait foi).
        $this->get($this->pathOf($this->reference($gone)));
        self::assertResponseStatusCodeSame(410);
    }

    public function testDraftSuspendedAndUnknownReferencesGiveTheSame404(): void
    {
        $drafts = [];
        foreach (['draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'suspended', 'deleted', 'cancelled'] as $status) {
            $drafts[$status] = $this->reference($this->fixtures->listing(['status' => $status, 'title' => 'Secret '.$status, 'photos' => 1]));
        }
        $public = $this->fixtures->listing(['title' => 'Annonce publique']);
        self::assertNotSame('', $this->reference($public));

        // Reference inconnue = reference de reference : meme corps, memes en-tetes.
        $this->get($this->pathOf('EM-2026-999999'));
        self::assertResponseStatusCodeSame(404);
        $unknown = ['body' => $this->bodyWithoutNonces(), 'headers' => $this->comparableHeaders()];
        self::assertStringNotContainsString('EM-2026-999999', $this->body(), 'The requested reference is never reflected');

        foreach (['draft', 'submitted', 'in_moderation', 'suspended', 'rejected'] as $status) {
            $this->get($this->pathOf($drafts[$status], 'secret-'.$status));
            self::assertResponseStatusCodeSame(404, $status);
            self::assertSame($unknown['body'], $this->bodyWithoutNonces(), $status.' body is byte for byte the unknown-reference body');
            self::assertSame($unknown['headers'], $this->comparableHeaders(), $status.' headers are the unknown-reference headers');
            self::assertStringNotContainsString('Secret', $this->body());
            self::assertStringNotContainsString($drafts[$status], $this->body());
        }
    }

    /**
     * @return array<string, list<string|null>>
     */
    private function comparableHeaders(): array
    {
        $headers = $this->client->getResponse()->headers->all();
        // Nonce de la CSP, date et jeton de profilage : propres a chaque requete.
        unset($headers['date'], $headers['content-security-policy'], $headers['x-debug-token'], $headers['x-debug-token-link'], $headers['x-robots-tag']);
        ksort($headers);

        return $headers;
    }

    public function testStaleSlugRedirects301ToTheCanonicalUrl(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Bel Appartement Neuf']);
        $reference = $this->reference($listing);
        $canonical = '/fr/listings/'.$reference.'-bel-appartement-neuf';

        foreach ([$this->pathOf($reference), $this->pathOf($reference, 'ancien-titre'), '/fr/listings/'.strtolower($reference).'-bel-appartement-neuf', $this->pathOf($reference, 'BEL-APPARTEMENT-NEUF')] as $stale) {
            $this->get($stale);
            self::assertResponseStatusCodeSame(301, $stale);
            self::assertSame($canonical, $this->client->getResponse()->headers->get('Location'), $stale);
        }

        $this->get($canonical);
        self::assertResponseStatusCodeSame(200);
    }

    public function testTrapSlugsNeverInjectHeadersOrReflectInput(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Annonce piege']);
        $reference = $this->reference($listing);
        $canonical = '/fr/listings/'.$reference.'-annonce-piege';

        foreach (['-%0d%0aSet-Cookie:hacked=1', '-%0d%0aLocation:%20evil.example', '-%3Cscript%3Ealert(1)%3C', '-..%5C..%5Cetc', '-%00', '-%22%3E%3Cimg%20src=x%20onerror=alert(1)%3E'] as $suffix) {
            $this->get('/fr/listings/'.$reference.$suffix);
            $response = $this->client->getResponse();
            self::assertSame(301, $response->getStatusCode(), $suffix);
            self::assertSame($canonical, $response->headers->get('Location'), $suffix);
            self::assertFalse($response->headers->has('Set-Cookie'), $suffix);
            self::assertStringNotContainsString("\n", (string) $response->headers->get('Location'));
            self::assertStringNotContainsString('evil.example', $response->headers->get('Location').$response->getContent());
            self::assertStringNotContainsString('<script', (string) $response->getContent());
        }

        // Cle sans reference valide ou chemin qui s'echappe (barre oblique) : 404, rien n'est reflete.
        foreach (['/fr/listings/../../admin', '/fr/listings/EM-2026-000001%2F..%2F..%2Fadmin', '/fr/listings/<script>alert(1)</script>', '/fr/listings/EM-26-1', '/fr/listings/'.$reference.'-a/b'] as $path) {
            $this->get($path);
            self::assertResponseStatusCodeSame(404, $path);
            self::assertStringNotContainsString('<script>alert', $this->body());
            self::assertStringNotContainsString('EM-26-1', $this->body());
        }
    }

    public function testStoredXssIsEscapedEverywhere(): void
    {
        $xss = '"><img src=x onerror=alert(1)><script>alert(2)</script>';
        $listing = $this->fixtures->listing([
            'title' => 'Titre '.$xss,
            'description' => "Ligne 1 {$xss}\nLigne 2 <b>gras</b>",
            'photos' => 2,
        ]);
        $this->connection->executeStatement('UPDATE listing_media SET caption = :c WHERE listing_id = (SELECT id FROM listing WHERE reference = :r) AND position = 0', ['c' => 'Legende '.$xss, 'r' => $this->reference($listing)]);

        // Le slug d'un titre piege est inoffensif (ASCII, sans balise) : on suit la redirection vers l'URL canonique.
        $this->get($this->pathOf($this->reference($listing)));
        $location = (string) $this->client->getResponse()->headers->get('Location');
        $this->get($location);

        self::assertResponseStatusCodeSame(200);
        $body = $this->body();
        self::assertStringNotContainsString('<script>alert(2)', $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringNotContainsString('<b>gras</b>', $body);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $body);
        // Les retours a la ligne sont conserves APRES echappement (nl2br).
        self::assertStringContainsString('<br />', $body);
        // Aucun element injecte dans le DOM.
        self::assertSelectorNotExists('main img[src="x"]');
        self::assertSelectorNotExists('main script');
        self::assertCount(0, $this->client->getCrawler()->filter('[onerror]'));
        // Le titre de la page reste du texte.
        self::assertStringNotContainsString('<title>Titre "><img', $body);
    }

    public function testSimilarListingsNeverIncludeTheCurrentOneOrNonPublished(): void
    {
        $current = $this->fixtures->listing(['title' => 'Annonce courante', 'city' => 'tunis-ville']);
        $good = $this->fixtures->listing(['title' => 'Voisine valide', 'city' => 'tunis-ville']);
        $others = [];
        foreach (['draft', 'suspended', 'submitted', 'rejected', 'sold', 'rented', 'archived', 'reserved', 'expired'] as $status) {
            $others[$status] = $this->reference($this->fixtures->listing(['title' => 'Voisine '.$status, 'city' => 'tunis-ville', 'status' => $status]));
        }
        $others['published but past its end date'] = $this->reference($this->fixtures->listing(['title' => 'Voisine perimee', 'city' => 'tunis-ville', 'expiresInDays' => -1, 'publishedDaysAgo' => 30]));

        $this->get($this->pathOf($this->reference($current), 'annonce-courante'));
        self::assertResponseStatusCodeSame(200);

        $similar = $this->client->getCrawler()->filter('#listing-similar')->html();
        self::assertStringContainsString($this->reference($good), $similar);
        self::assertStringNotContainsString($this->reference($current), $similar);
        foreach ($others as $label => $reference) {
            self::assertStringNotContainsString($reference, $similar, $label.' must not be suggested');
        }
    }

    public function testUnknownReferencesAreRateLimitedAgainstEnumeration(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->get($this->pathOf(\sprintf('EM-2026-%06d', 800_000 + $i)));
            self::assertResponseStatusCodeSame(404, 'miss '.($i + 1));
        }
        $this->get($this->pathOf('EM-2026-800999'));
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }
}
