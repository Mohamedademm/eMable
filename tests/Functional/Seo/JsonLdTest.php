<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use App\Property\Domain\Operation;
use App\Property\Domain\RentPeriod;

/**
 * JSON-LD (Lot 4.S, L4-l) : relu avec json_decode depuis le DOM ; fidele aux donnees publiques (aucune adresse exacte, aucun contact) ;
 * valeurs absentes omises ; echappement de la fermeture de balise.
 */
final class JsonLdTest extends SeoWebTestCase
{
    private const TRAP = '</script><img src=x onerror=alert(1)> "Villa" & \'Luxe\'';

    /** @return array<string, mixed> */
    private function listingBlock(): array
    {
        foreach ($this->jsonLd() as $block) {
            if (\is_array($block) && 'RealEstateListing' === ($block['@type'] ?? null)) {
                return $block;
            }
        }
        self::fail('no RealEstateListing block');
    }

    public function testScriptBreakoutTitleIsEscapedAndStillValidJson(): void
    {
        $listing = $this->fixtures->listing(['title' => self::TRAP, 'description' => 'Description </script><script>alert(2)</script> fin']);
        $this->getPath('/fr/listings/'.$listing->getReference());
        self::assertResponseRedirects(null, 301);
        $this->client->followRedirect();

        self::assertResponseStatusCodeSame(200);
        $body = $this->body();
        // La chaine piegee n'apparait JAMAIS telle quelle (ni dans le JSON-LD ni ailleurs) : < > & ' " y sont echappes.
        self::assertStringNotContainsString('</script><img', $body);
        self::assertStringNotContainsString('<script>alert(2)', $body);
        self::assertStringNotContainsString('<img src=x', $body);

        // Seuls les scripts attendus existent : theme, importmap/module, JSON-LD ; aucun ne sort de sa balise.
        $blocks = $this->client->getCrawler()->filter('script[type="application/ld+json"]');
        self::assertSame(2, $blocks->count(), 'RealEstateListing + BreadcrumbList');
        $nonce = (string) $this->client->getCrawler()->filter('meta[name="csp-nonce"]')->attr('content');
        self::assertNotSame('', $nonce);
        foreach ($blocks as $block) {
            \assert($block instanceof \DOMElement);
            self::assertSame($nonce, $block->getAttribute('nonce'), 'the JSON-LD block carries the request nonce');
            self::assertStringNotContainsString('<', $block->textContent);
        }
        self::assertSame(0, $this->client->getCrawler()->filter('img[onerror]')->count());

        // Le JSON reste VALIDE et relit la valeur d'origine a l'identique.
        $json = $this->listingBlock();
        self::assertSame(self::TRAP, $json['name']);
        self::assertStringContainsString('</script><script>alert(2)</script>', $json['description']);
    }

    public function testHiddenAddressAndContactAreOmitted(): void
    {
        foreach ([true, false] as $hide) {
            $listing = $this->fixtures->listing([
                'title' => 'Villa discrete jsonld '.var_export($hide, true),
                'lat' => '36.806512', 'lng' => '10.181234', 'hideAddress' => $hide,
                'addressLine' => 'Rue Secrete 12 Residence Zebda',
                'contactName' => 'Zebda Contact', 'contactPhone' => '+21699887766', 'contactEmail' => 'zebda-contact@example.test',
                'photos' => 1,
            ]);
            $this->getPath('/fr/listings/'.$listing->getReference());
            $this->client->followRedirect();
            self::assertResponseStatusCodeSame(200);

            $raw = '';
            foreach ($this->client->getCrawler()->filter('script[type="application/ld+json"]') as $node) {
                $raw .= $node->textContent;
            }
            foreach (['Rue Secrete', 'Zebda', '36.806512', '10.181234', '806512', '181234', '21699887766', '99887766', 'zebda-contact@example.test', 'mailto', 'tel:', 'telephone', 'email', 'streetAddress', 'contactPoint'] as $secret) {
                self::assertStringNotContainsString($secret, $raw, '"'.$secret.'" must not be in the JSON-LD (hideExactAddress='.var_export($hide, true).')');
            }
            // Zone arrondie a 0,01 degre, decrite comme une zone (cercle), jamais un point.
            $geo = $this->listingBlock()['contentLocation']['geo'];
            self::assertSame('GeoCircle', $geo['@type']);
            self::assertEqualsWithDelta(36.81, $geo['geoMidpoint']['latitude'], 1e-9);
            self::assertEqualsWithDelta(10.18, $geo['geoMidpoint']['longitude'], 1e-9);
            self::assertSame(800, $geo['geoRadius']);
        }
    }

    public function testAbsentValuesAreOmittedNeverNullOrUndefined(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Sans prix ni photo', 'price' => null, 'area' => null, 'district' => null]);
        $this->getPath('/fr/listings/'.$listing->getReference().'-sans-prix-ni-photo');
        self::assertResponseStatusCodeSame(200);

        $json = $this->listingBlock();
        self::assertArrayNotHasKey('offers', $json, 'price on request: no Offer');
        self::assertArrayNotHasKey('image', $json, 'no photo: no image');
        self::assertArrayNotHasKey('geo', $json['contentLocation'], 'no coordinates: no geo');
        $raw = json_encode($this->jsonLd(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('null', $raw);
        self::assertStringNotContainsString('undefined', $raw);
        self::assertStringNotContainsString('""', $raw);
        // Aucun `null` ni liste vide a aucun niveau.
        array_walk_recursive($json, static function (mixed $value): void {
            self::assertNotNull($value);
        });
    }

    public function testSaleAndRentOffersDescribeTheRealPrice(): void
    {
        $sale = $this->fixtures->listing(['title' => 'Vente prix', 'price' => 250_000_500, 'photos' => 1]);
        $this->getPath('/fr/listings/'.$sale->getReference().'-vente-prix');
        $offer = $this->listingBlock()['offers'];
        self::assertSame('Offer', $offer['@type']);
        self::assertSame('250000.500', $offer['price']);
        self::assertSame('TND', $offer['priceCurrency']);
        self::assertSame('http://purl.org/goodrelations/v1#Sell', $offer['businessFunction']);
        self::assertSame('https://schema.org/InStock', $offer['availability']);
        self::assertArrayNotHasKey('priceSpecification', $offer);

        $rent = $this->fixtures->listing(['title' => 'Location prix', 'operation' => Operation::Rent, 'price' => 900_000, 'rentPeriod' => RentPeriod::Month]);
        $this->getPath('/fr/listings/'.$rent->getReference().'-location-prix');
        $offer = $this->listingBlock()['offers'];
        self::assertSame('900.000', $offer['price']);
        self::assertSame('http://purl.org/goodrelations/v1#LeaseOut', $offer['businessFunction']);
        self::assertSame('MON', $offer['priceSpecification']['unitCode']);
    }

    public function testReservedListingDoesNotClaimAvailability(): void
    {
        $listing = $this->fixtures->listing(['status' => 'reserved', 'title' => 'Reservee jsonld']);
        $this->getPath('/fr/listings/'.$listing->getReference().'-reservee-jsonld');

        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey('availability', $this->listingBlock()['offers']);
    }

    public function testBreadcrumbAndUrlsAreAbsoluteOnTheTrustedHost(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Fil ariane', 'city' => 'tunis-ville']);
        $this->getPath('/ar/listings/'.$listing->getReference().'-fil-ariane');

        $blocks = $this->jsonLd();
        $breadcrumb = array_values(array_filter($blocks, static fn (mixed $b): bool => 'BreadcrumbList' === ($b['@type'] ?? null)))[0];
        self::assertSame([1, 2, 3, 4], array_column($breadcrumb['itemListElement'], 'position'));
        foreach ($breadcrumb['itemListElement'] as $item) {
            self::assertStringStartsWith(self::ORIGIN.'/ar', $item['item']);
        }
        self::assertSame(self::ORIGIN.'/ar/listings/'.$listing->getReference().'-fil-ariane', $this->listingBlock()['url']);
    }

    public function testAgencyPublishesOnlyItsPublicProfile(): void
    {
        $organization = $this->createOrganization('agence-jsonld');
        $this->connection->executeStatement(
            "UPDATE organization SET public_profile_enabled = true, public_description = 'Presentation </script><b>x</b>', public_areas = 'La Marsa' WHERE id = ?",
            [$organization->getId()->toRfc4122()],
        );
        $this->getPath('/fr/agencies/agence-jsonld');

        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('</script><b>', $this->body());
        $organizationBlock = $this->jsonLd()[0];
        self::assertSame('Organization', $organizationBlock['@type']);
        self::assertSame('Agence agence-jsonld', $organizationBlock['name']);
        self::assertSame('La Marsa', $organizationBlock['areaServed']);
        foreach (['telephone', 'email', 'address', 'contactPoint', 'logo'] as $absent) {
            self::assertArrayNotHasKey($absent, $organizationBlock, $absent.' is not published (no contact, no logo uploaded)');
        }
    }

    public function testAgencyLogoIsAnAbsoluteUrlOnTheTrustedHostWithoutLocaleParameter(): void
    {
        $organization = $this->createOrganization('agence-logo-seo');
        $this->connection->executeStatement(
            "UPDATE organization SET public_profile_enabled = true, logo_key = 'ab/logo-seo', logo_mime_type = 'image/png' WHERE id = ?",
            [$organization->getId()->toRfc4122()],
        );
        $this->getPath('/fr/agencies/agence-logo-seo');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::ORIGIN.'/media/agency/agence-logo-seo/logo', $this->jsonLd()[0]['logo']);
        self::assertSame(self::ORIGIN.'/media/agency/agence-logo-seo/logo', $this->social()['og:image']);
    }
}
