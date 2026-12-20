<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\Home;

use App\Property\Domain\Operation;
use App\Tests\Functional\Public\PublicWebTestCase;

/**
 * Accueil (Lot 4.B, L4-k) : recherche principale REELLE (formulaire GET vers le catalogue), annonces recentes de la porte de lecture publique.
 */
final class HomeSearchTest extends PublicWebTestCase
{
    public function testTheSearchFormReallySearchesTheCatalogue(): void
    {
        $sale = $this->fixtures->listing(['title' => 'Appartement a vendre', 'type' => 'apartment', 'price' => 200_000_000]);
        $dear = $this->fixtures->listing(['title' => 'Appartement luxe', 'type' => 'apartment', 'price' => 900_000_000]);
        $villa = $this->fixtures->listing(['title' => 'Villa a vendre', 'type' => 'villa', 'price' => 150_000_000]);
        $rent = $this->fixtures->listing(['title' => 'Appartement a louer', 'type' => 'apartment', 'operation' => Operation::Rent, 'price' => 800_000]);

        $crawler = $this->get('/fr');
        self::assertResponseStatusCodeSame(200);
        $form = $crawler->filter('form#recherche');
        self::assertCount(1, $form);
        self::assertSame('get', strtolower((string) $form->attr('method')));
        self::assertSame('/fr/listings', $form->attr('action'));
        // Types : ceux du referentiel actif (donnees reelles), pas une liste figee dans le gabarit.
        self::assertGreaterThanOrEqual(10, $crawler->filter('#search-type option')->count());

        $this->client->submit($form->form(['op' => 'buy', 'type' => 'apartment', 'price_max' => '500000']));
        // La soumission GET renvoie directement le catalogue filtre.
        self::assertResponseStatusCodeSame(200);
        self::assertSame('/fr/listings', $this->client->getRequest()->getPathInfo());
        self::assertSame(['op' => 'buy', 'type' => 'apartment', 'price_max' => '500000'], array_intersect_key($this->client->getRequest()->query->all(), array_flip(['op', 'type', 'price_max'])));
        $body = $this->body();
        self::assertStringContainsString($sale->getReference(), $body);
        self::assertStringNotContainsString($dear->getReference(), $body, 'budget max respected');
        self::assertStringNotContainsString($villa->getReference(), $body, 'type respected');
        self::assertStringNotContainsString($rent->getReference(), $body, 'operation respected');
    }

    public function testNavigationTabPreselectsRentAndUnknownValuesFallBackToBuy(): void
    {
        $this->get('/fr', ['transaction' => 'rent']);
        self::assertSelectorExists('input[name="op"][value="rent"][checked]');
        self::assertSelectorNotExists('input[name="op"][value="buy"][checked]');

        $this->get('/fr', ['transaction' => '<script>x</script>']);
        self::assertSelectorExists('input[name="op"][value="buy"][checked]');
        self::assertStringNotContainsString('<script>x', $this->body());
    }

    public function testLatestListingsAreTheEightNewestAvailableOnes(): void
    {
        $available = [];
        for ($i = 1; $i <= 10; ++$i) {
            $available[$i] = $this->fixtures->listing(['title' => 'Annonce '.$i, 'publishedDaysAgo' => 30 - $i])->getReference();
        }
        $hidden = [];
        foreach (['draft', 'suspended', 'sold', 'rejected', 'reserved'] as $status) {
            $hidden[$status] = $this->fixtures->listing(['title' => 'Cachee '.$status, 'status' => $status, 'publishedDaysAgo' => 0])->getReference();
        }
        $hidden['past end date'] = $this->fixtures->listing(['title' => 'Perimee', 'expiresInDays' => -1, 'publishedDaysAgo' => 0])->getReference();

        $this->get('/fr');

        self::assertSelectorCount(8, '#home-latest article[data-card="public-listing"]');
        $body = $this->body();
        foreach ([10, 9, 8, 7, 6, 5, 4, 3] as $i) {
            self::assertStringContainsString($available[$i], $body, 'newest '.$i);
        }
        self::assertStringNotContainsString($available[1], $body);
        self::assertStringNotContainsString($available[2], $body);
        foreach ($hidden as $label => $reference) {
            self::assertStringNotContainsString($reference, $body, $label);
        }
        self::assertSame('no-cache, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'));
    }

    public function testHomeWithoutListingsShowsAnEmptyStateNotInventedContent(): void
    {
        $this->get('/fr');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('#home-latest-empty');
        self::assertSelectorNotExists('#home-latest article');
        self::assertSelectorNotExists('#home-agencies');
        self::assertSelectorNotExists('#home-cities');
    }

    public function testHomeIsServedInTheThreeLanguagesWithoutRawKeysForExistingText(): void
    {
        foreach (['fr' => 'ltr', 'ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir) {
            $this->get('/'.$locale);
            self::assertResponseStatusCodeSame(200, $locale);
            self::assertSelectorExists('html[lang="'.$locale.'"][dir="'.$dir.'"]');
            self::assertSelectorExists('form#recherche[action="/'.$locale.'/listings"]');
        }
    }
}
