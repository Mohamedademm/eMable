<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use App\Identity\Domain\Organization;

/**
 * hreflang (Lot 4.S, L4-l) : fr/ar/en + x-default, absolus sur l'hote de confiance, RECIPROQUES (A -> B implique B -> A), lus dans le DOM.
 */
final class HreflangTest extends SeoWebTestCase
{
    public function testAlternatesAreReciprocalForEveryPublicPage(): void
    {
        $organization = $this->createOrganization('agence-hreflang');
        $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = true WHERE id = ?', [$organization->getId()->toRfc4122()]);
        $listing = $this->fixtures->listing([
            'title' => 'Villa hreflang', 'city' => 'tunis-ville', 'type' => 'villa',
            'organization' => $this->em->getReference(Organization::class, $organization->getId()),
        ]);

        $pages = [
            'home' => '/fr',
            'catalog by operation' => '/fr/listings?op=buy',
            'catalog by operation and type' => '/fr/listings?op=buy&type=villa',
            'city' => '/fr/cities/tunis-ville',
            'city and type' => '/fr/cities/tunis-ville/villa',
            'agency' => '/fr/agencies/agence-hreflang',
            'listing' => '/fr/listings/'.$listing->getReference().'-villa-hreflang',
        ];

        foreach ($pages as $label => $path) {
            $this->getPath($path);
            self::assertResponseStatusCodeSame(200, $label);
            $alternates = $this->alternates();
            self::assertSame(['fr', 'ar', 'en', 'x-default'], array_keys($alternates), $label);
            self::assertSame($alternates['fr'], $alternates['x-default'], $label.': x-default is the default language');
            self::assertSame(self::ORIGIN.$path, $alternates['fr'], $label);
            self::assertSame($alternates['fr'], $this->canonical(), $label);

            foreach ($alternates as $hreflang => $href) {
                $target = $this->localPath($href);
                if ('x-default' !== $hreflang) {
                    self::assertStringStartsWith('/'.$hreflang, $target, $label);
                }
                // La page cible existe, se declare la meme famille et son canonique est elle-meme : reciprocite.
                $this->getPath($target);
                self::assertResponseStatusCodeSame(200, $label.' '.$hreflang);
                self::assertSame($alternates, $this->alternates(), $label.': '.$hreflang.' must list the same alternates (reciprocity)');
                self::assertSame($href, $this->canonical(), $label.' '.$hreflang);
            }
        }
    }

    public function testNoindexPagesDeclareNoAlternates(): void
    {
        $this->fixtures->listing(['city' => 'tunis-ville']);

        foreach (['/fr/listings?op=buy&sort=price_asc', '/fr/listings?op=buy&page=2', '/fr/listings?q=villa', '/fr/cities/carthage'] as $path) {
            $this->getPath($path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertSame([], $this->alternates(), $path);
            self::assertSame(['noindex,follow'], $this->robotsMeta(), $path);
        }
    }

    public function testGonePageAndUnknownReferenceCarryNoAlternatesNorCanonical(): void
    {
        $gone = $this->fixtures->listing(['status' => 'sold', 'title' => 'Vendue']);

        foreach (['/fr/listings/'.$gone->getReference(), '/fr/listings/EM-2026-999999'] as $path) {
            $this->getPath($path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [404, 410], $path);
            self::assertSame([], $this->alternates(), $path);
            self::assertNull($this->canonical(), $path);
            self::assertSame([], $this->social(), $path);
            self::assertSame([], $this->jsonLd(), $path);
        }
    }
}
