<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Tests\Support\Media\ImageFixtures;

/**
 * Doublons (L2-h) et duplication controlee : un doublon exact chez le meme proprietaire est annonce au recapitulatif
 * et BLOQUE a la soumission ; la copie est un nouveau brouillon (autre bien, autre reference, sans photo).
 */
final class DuplicatesTest extends PropertyWebTestCase
{
    public function testAnExactDuplicateOfTheSameOwnerIsWarnedThenBlockedAtSubmission(): void
    {
        $first = $this->draftFor(self::ALICE);
        $second = $this->draftFor(self::ALICE);
        $this->actAs(self::ALICE);

        // Le premier passe.
        $page = $this->get('/fr/my-listings/'.$first.'/edit/review');
        self::assertCount(0, $page->filter('#review-duplicate'), 'les brouillons ne se bloquent pas entre eux');
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($first));

        // Le second est signale AVANT l'envoi, avec la reference de l'annonce deja soumise...
        $page = $this->get('/fr/my-listings/'.$second.'/edit/review');
        self::assertCount(1, $page->filter('#review-duplicate'));
        self::assertStringContainsString((string) $this->listingRow($first)['reference'], $page->filter('#review-duplicate')->text());
        self::assertStringContainsString($this->trans('property.listing.duplicate'), $page->filter('#review-duplicate')->text());

        // ... et refuse a l'envoi, sans rien changer.
        $versionBefore = $this->listingRow($second)['version'];
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertSame(422, $this->httpStatus());
        $page = $this->client->getCrawler();
        self::assertCount(1, $page->filter('#review-duplicate'));
        self::assertSame('draft', $this->statusOf($second));
        self::assertSame($versionBefore, $this->listingRow($second)['version']);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM audit_log WHERE action = \'property.listing.submit\' AND subject_id = :s', ['s' => $second]));
    }

    public function testTheBlockIsLiftedByChangingThePriceAndDoesNotApplyToAnotherOwner(): void
    {
        $this->draftFor(self::ALICE, null, ['price' => 250_000_000]);
        $other = $this->draftFor(self::ALICE, null, ['price' => 250_000_000]);
        $bob = $this->draftFor(self::BOB, null, ['price' => 250_000_000]);

        $this->actAs(self::ALICE);
        $first = $this->listingIdsOf(self::ALICE)[0];
        $page = $this->get('/fr/my-listings/'.$first.'/edit/review');
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertSame('submitted', $this->statusOf($first));

        // Meme proprietaire, meme prix : bloque. Prix different : passe.
        $this->client->request('POST', '/fr/my-listings/'.$other.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$other)]);
        self::assertSame(422, $this->httpStatus());
        $this->postStep($other, 'description', ['title' => 'Bel appartement lumineux a Tunis', 'description' => 'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.', 'priceMode' => 'fixed', 'amount' => '260000']);
        $this->client->request('POST', '/fr/my-listings/'.$other.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$other)]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($other));

        // Un autre proprietaire n'est pas bloque par les annonces d'alice.
        $this->actAs(self::BOB);
        $this->client->request('POST', '/fr/my-listings/'.$bob.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$bob)]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($bob));
    }

    public function testDuplicatingCreatesANewDraftWithoutPhotosStatusOrHistory(): void
    {
        $source = $this->draftFor(self::ALICE);
        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings/'.$source.'/edit/review');
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertSame('submitted', $this->statusOf($source));

        $page = $this->get('/fr/my-listings');
        $token = $this->tokenIn($page, 'li[data-listing="'.$source.'"] form[action$="/duplicate"]');
        $listingsBefore = $this->listingCount();
        $this->client->request('POST', '/fr/my-listings/'.$source.'/duplicate', ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/fr/my-listings/([0-9a-f-]{36})/edit/description$#', (string) $this->client->getResponse()->headers->get('Location'));
        $copy = $this->redirectedListingId();
        self::assertStringContainsString($this->trans('property.my.duplicated'), $this->flashText($this->followAll()));

        $a = $this->listingRow($source);
        $b = $this->listingRow($copy);
        self::assertSame($this->listingCount(), $listingsBefore + 1);
        self::assertNotSame($a['id'], $b['id']);
        self::assertNotSame($a['reference'], $b['reference']);
        self::assertNotSame($a['property_id'], $b['property_id'], 'un nouveau bien : la copie ne partage rien avec l\'original');
        self::assertNotSame($a['property_reference'], $b['property_reference']);
        self::assertSame('draft', $b['status'], 'jamais le statut de la source');
        self::assertNull($b['submitted_at']);
        self::assertNull($b['published_at']);
        self::assertNull($b['moderation_reason']);
        foreach (['title', 'description', 'operation', 'price_mode', 'price_amount', 'contact_name', 'contact_phone'] as $same) {
            self::assertSame($a[$same], $b[$same], $same);
        }
        self::assertSame($a['owner_id'], $b['owner_id']);
        self::assertSame(0, $this->mediaCount($copy), 'les photos ne sont pas copiees');
        self::assertSame(1, $this->mediaCount($source));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM listing_status_history WHERE listing_id = :l', ['l' => $copy]), 'historique propre a la copie');
        self::assertSame(1, $this->auditCount('property.listing.duplicated', $this->user(self::ALICE)->getId()->toRfc4122()));
        self::assertSame('submitted', $this->statusOf($source), 'l\'original ne change pas');

        // Meme bien physique : memes caracteristiques et equipements.
        $pa = $this->row('SELECT type_id, city_id, district_id, living_area, rooms FROM property WHERE id = :p', ['p' => $a['property_id']]);
        $pb = $this->row('SELECT type_id, city_id, district_id, living_area, rooms FROM property WHERE id = :p', ['p' => $b['property_id']]);
        self::assertSame($pa, $pb);

        // Controle de la copie : identique a une annonce soumise du meme proprietaire => refusee a la soumission, meme avec une photo.
        $this->uploadPhotos($copy, [[ImageFixtures::jpeg(900, 600), 'copie.jpg']]);
        $this->client->request('POST', '/fr/my-listings/'.$copy.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$copy)]);
        self::assertSame(422, $this->httpStatus());
        $review = $this->client->getCrawler();
        self::assertCount(1, $review->filter('#review-duplicate'));
        self::assertCount(0, $review->filter('#review-missing'), 'seul le doublon bloque');
        self::assertSame('draft', $this->statusOf($copy));
    }

    public function testAnAgencyManagerDuplicatesIntoTheSameAgency(): void
    {
        $source = $this->draftFor(self::A_AGENT, $this->agencyA);
        $this->actAs(self::A_MANAGER);
        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$source.'/duplicate', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$source.'"] form[action$="/duplicate"]')]);
        self::assertResponseRedirects();
        $copy = $this->listingRow($this->redirectedListingId());

        self::assertSame($this->agencyA, $copy['organization_id'], 'meme agence que la source');
        self::assertSame($this->user(self::A_MANAGER)->getId()->toRfc4122(), $copy['owner_id'], 'responsable = celui qui duplique');
    }

    /**
     * @return list<string>
     */
    private function listingIdsOf(string $email): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT l.id FROM listing l JOIN property p ON p.id = l.property_id WHERE p.owner_id = :o ORDER BY l.created_at ASC, l.id ASC',
            ['o' => $this->user($email)->getId()->toRfc4122()],
        ));
    }
}
