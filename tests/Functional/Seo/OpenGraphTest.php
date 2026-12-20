<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

/**
 * Open Graph et Twitter (Lot 4.S, L4-l) : l'image est la variante `large` de la photo principale d'une annonce VISIBLE, jamais une autre ;
 * aucune balise pour 404/410.
 */
final class OpenGraphTest extends SeoWebTestCase
{
    /** @return list<string> identifiants des photos d'une annonce */
    private function photoIds(string $reference): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT m.id FROM listing_media m JOIN listing l ON l.id = m.listing_id WHERE l.reference = ? ORDER BY m.position', [$reference]));
    }

    public function testImageIsNeverFromANonPublishedListing(): void
    {
        $published = $this->fixtures->listing(['title' => 'Publiee avec photo', 'photos' => 2]);
        $others = [];
        foreach (['draft', 'submitted', 'in_moderation', 'rejected', 'suspended', 'sold', 'archived'] as $status) {
            $others[$status] = $this->fixtures->listing(['status' => $status, 'photos' => 1, 'title' => 'Annonce '.$status]);
        }
        $others['expired-not-swept'] = $this->fixtures->listing(['photos' => 1, 'title' => 'Perimee photo', 'expiresInDays' => -1, 'publishedDaysAgo' => 10]);

        $this->getPath('/fr/listings/'.$published->getReference().'-publiee-avec-photo');
        self::assertResponseStatusCodeSame(200);
        $social = $this->social();
        $primary = $this->photoIds($published->getReference())[0];
        self::assertSame(self::ORIGIN.'/media/'.$primary.'/large', $social['og:image'], 'the large variant of the primary photo');
        self::assertSame($social['og:image'], $social['twitter:image']);
        self::assertSame('summary_large_image', $social['twitter:card']);
        self::assertSame('Facade', $social['og:image:alt']);
        self::assertSame(self::ORIGIN.'/fr/listings/'.$published->getReference().'-publiee-avec-photo', $social['og:url']);
        self::assertSame('Publiee avec photo', $social['og:title']);

        foreach ($others as $status => $listing) {
            $photo = $this->photoIds($listing->getReference())[0];
            $this->getPath('/fr/listings/'.$listing->getReference());
            self::assertContains($this->client->getResponse()->getStatusCode(), [404, 410], $status);
            self::assertSame([], $this->social(), $status.': no Open Graph tag for a 404/410');
            self::assertStringNotContainsString($photo, $this->body(), $status.': the photo of a non-published listing is never in the page');
            self::assertStringNotContainsString('og:', $this->body(), $status);
        }
    }

    public function testNoPhotoMeansASmallCardAndNoImageTag(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Sans photo og']);
        $this->getPath('/fr/listings/'.$listing->getReference().'-sans-photo-og');

        $social = $this->social();
        self::assertArrayNotHasKey('og:image', $social);
        self::assertArrayNotHasKey('twitter:image', $social);
        self::assertSame('summary', $social['twitter:card']);
    }

    public function testTextIsTruncatedAndEscaped(): void
    {
        $title = 'Titre <b>"gras"</b> & co';
        $listing = $this->fixtures->listing(['title' => $title, 'description' => str_repeat("Une longue phrase sur le bien.\n", 40)]);
        $this->getPath('/fr/listings/'.$listing->getReference());
        $this->client->followRedirect();

        $social = $this->social();
        self::assertSame($title, $social['og:title'], 'the DOM value is the original text (escaped in the markup, decoded by the parser)');
        self::assertLessThanOrEqual(200, mb_strlen($social['og:description']));
        self::assertStringEndsWith('…', $social['og:description']);
        self::assertStringNotContainsString("\n", $social['og:description']);
        self::assertStringNotContainsString('<b>', $this->body());
        // Chaque balise a UN contenu : aucun attribut cree par une injection.
        foreach ($this->client->getCrawler()->filter('head meta[property^="og:"]') as $node) {
            \assert($node instanceof \DOMElement);
            self::assertSame(['property', 'content'], array_values(array_map(static fn (\DOMAttr $a): string => $a->name, iterator_to_array($node->attributes))));
        }
    }

    public function testLocalesAreDeclared(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Locale og']);
        $this->getPath('/ar/listings/'.$listing->getReference().'-locale-og');

        self::assertSame('ar_AR', $this->social()['og:locale']);
    }
}
