<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

/**
 * Recherche par reference exacte (L4-d) : motif strict, egalite, redirection 302 ; jamais un LIKE ; 404 identique pour tout ce qui n'est
 * pas public (on ne revele pas l'existence d'un brouillon).
 */
final class ReferenceLookupTest extends SearchWebTestCase
{
    public function testAnExactPublicReferenceRedirects302ToTheListing(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Villa avec piscine']);
        $reference = $listing->getReference();

        $this->get('/fr/listings/ref/'.$reference);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/fr/listings/'.$reference, $this->client->getResponse()->headers->get('Location'));

        // Lu aussi en minuscules / avec espaces, et depuis le formulaire du catalogue (parametre ref).
        $this->get('/en/listings/ref/'.strtolower($reference));
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/en/listings/'.$reference, $this->client->getResponse()->headers->get('Location'));

        $this->get('/fr/listings', ['ref' => ' '.strtolower($reference).' ']);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/fr/listings/ref/'.$reference, $this->client->getResponse()->headers->get('Location'));
    }

    public function testAReservedOrGoneListingIsRedirectedToItsPageWhichDecidesTheStatus(): void
    {
        $sold = $this->fixtures->listing(['status' => 'sold']);
        $reserved = $this->fixtures->listing(['status' => 'reserved']);

        foreach ([$sold, $reserved] as $listing) {
            $this->get('/fr/listings/ref/'.$listing->getReference());
            self::assertResponseStatusCodeSame(302);
        }
    }

    public function testDraftAndOtherNonPublicReferencesGiveTheSame404AsAnUnknownOne(): void
    {
        $this->fixtures->listing(['title' => 'Annonce publique voisine']);
        // Le noyau de test est en debug : la page d'erreur de Symfony contient l'URL. On compare donc ce qui produit la page (l'exception
        // levee : classe, message, code, en-tetes), qui est rendue ensuite par le MEME gabarit error404 (Lot 3.D) sans la moindre donnee.
        $unknown = $this->notFoundOf('/fr/listings/ref/EM-2026-999999');
        self::assertSame(404, $unknown['status']);

        foreach (['draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'suspended', 'deleted', 'cancelled'] as $status) {
            $listing = $this->fixtures->listing(['status' => $status, 'title' => 'Secret '.$status]);
            $thrown = $this->notFoundOf('/fr/listings/ref/'.$listing->getReference());

            self::assertSame($unknown, $thrown, 'Same 404 as an unknown reference: '.$status);
            self::assertStringNotContainsString('Secret', json_encode($thrown, \JSON_THROW_ON_ERROR));
        }
    }

    public function testAMalformedReferenceGivesTheSame404AsAnUnknownOne(): void
    {
        $unknown = $this->notFoundOf('/fr/listings/ref/EM-2026-999999');

        foreach (['EM-2026-', 'EM-', 'EP-2026-700001', 'EM-2026-70%'] as $bad) {
            self::assertSame($unknown, $this->notFoundOf('/fr/listings/ref/'.rawurlencode($bad)), $bad);
        }
    }

    public function testATruncatedOrMalformedReferenceIsNeverAPrefixSearch(): void
    {
        $listing = $this->fixtures->listing();
        $reference = $listing->getReference();

        foreach ([substr($reference, 0, -1), substr($reference, 0, -3), 'EM-2026-', 'EM-', '%', 'EM-2026-70%', $reference.'x', $reference.'%', str_replace('EM', 'EP', $reference)] as $bad) {
            $this->get('/fr/listings/ref/'.rawurlencode($bad));
            self::assertResponseStatusCodeSame(404, $bad);
        }
        // Dans le formulaire du catalogue, une reference invalide est ignoree (jamais un LIKE) et la recherche normale s'affiche.
        $this->get('/fr/listings', ['ref' => substr($reference, 0, -2)]);
        self::assertResponseIsSuccessful();
    }

    public function testLookupsAreLimitedPerIpAgainstEnumeration(): void
    {
        $listing = $this->fixtures->listing();

        for ($i = 0; $i < 10; ++$i) {
            $this->get('/fr/listings/ref/'.$listing->getReference());
            self::assertResponseStatusCodeSame(302);
        }
        $this->get('/fr/listings/ref/'.$listing->getReference());
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }

    /**
     * @return array{class: class-string, message: string, status: int, headers: array<string, string>}
     */
    private function notFoundOf(string $url): array
    {
        $this->client->catchExceptions(false);
        try {
            $this->get($url);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return ['class' => $e::class, 'message' => $e->getMessage(), 'status' => $e->getStatusCode(), 'headers' => $e->getHeaders()];
        } finally {
            $this->client->catchExceptions(true);
        }

        self::fail('A 404 was expected for '.$url);
    }
}
