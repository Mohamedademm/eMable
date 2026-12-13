<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Application\ListingModerationService;
use App\Property\Domain\Listing;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\Uid\Uuid;

/**
 * Parcours complet d'un particulier par le navigateur : creation en etapes, brouillon, photos, recapitulatif, soumission,
 * moderation (service Lot 2.A), correction, resoumission, publication. Le CONTENU des pages est verifie, pas seulement les codes.
 */
final class OwnerJourneyTest extends PropertyWebTestCase
{
    public function testFullJourneyFromAnEmptyAccountToPublication(): void
    {
        $this->actAs(self::ALICE);

        // "Mes annonces" vide : etat vide explicite et appel a creer.
        $page = $this->get('/fr/my-listings');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($this->trans('property.my.empty'), $this->pageText());
        self::assertCount(1, $page->filter('a#new-listing'));

        // Etape 1 : transaction. Un particulier sans agence n'a pas de selecteur d'espace.
        $page = $this->get('/fr/my-listings/new');
        self::assertResponseIsSuccessful();
        self::assertSame($this->trans('wizard.step.transaction'), trim($page->filter('h2')->first()->text()));
        self::assertCount(0, $page->filter('select#scope'), 'sans agence, pas de selecteur');
        self::assertSame(1, $page->filter('.wizard-steps [aria-current="step"]')->count());
        $this->client->submit($page->filter('#wizard-transaction-form')->form(['operation' => 'sale']));
        self::assertSame('/fr/my-listings/new/type', $this->currentPath());
        self::assertSame(0, $this->listingCount(), 'rien n\'est cree avant la localisation');

        // Etape 2 : type (les types actifs du referentiel, dans la langue de la page).
        $page = $this->client->getCrawler();
        self::assertStringContainsString('Appartement', $page->filter('#wizard-type-form')->text());
        $this->client->submit($page->filter('#wizard-type-form')->form(['type' => 'apartment']));
        self::assertSame('/fr/my-listings/new/location', $this->currentPath());
        self::assertSame(0, $this->propertyCount());

        // Etape 3 : localisation. L'envoi cree le brouillon.
        $page = $this->client->getCrawler();
        self::assertStringContainsString('Appartement', $page->filter('#wizard-summary')->text());
        self::assertSame(1, $page->filter('input[name="location_form[hideExactAddress]"][checked]')->count(), 'adresse masquee par defaut');
        $this->client->submit($page->filter('#wizard-form')->form([
            'location_form[city]' => 'tunis-ville',
            'location_form[district]' => 'tunis-lac-1',
            'location_form[addressLine]' => '12 rue des Berges du Lac',
            'location_form[latitude]' => '36.832100',
            'location_form[longitude]' => '10.236400',
        ]));
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/fr/my-listings/([0-9a-f-]{36})/edit/details$#', (string) $this->client->getResponse()->headers->get('Location'));
        $id = $this->redirectedListingId();
        $this->followAll();
        self::assertStringContainsString($this->trans('wizard.draft_created'), $this->flashText($this->client->getCrawler()));

        $row = $this->listingRow($id);
        self::assertSame('draft', $row['status']);
        self::assertSame('sale', $row['operation']);
        self::assertMatchesRegularExpression('/^EM-\d{4}-\d{6}$/', (string) $row['reference']);
        self::assertSame($this->user(self::ALICE)->getId()->toRfc4122(), $row['owner_id'], 'le proprietaire est l\'utilisateur connecte');
        self::assertNull($row['organization_id'], 'un particulier n\'a pas d\'agence');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM property p JOIN city c ON c.id = p.city_id JOIN district d ON d.id = p.district_id WHERE p.id = :p AND c.code = \'tunis-ville\' AND d.code = \'tunis-lac-1\' AND p.hide_exact_address', ['p' => $row['property_id']]));

        // Etape 4 : caracteristiques.
        $page = $this->postStep($id, 'details', [
            'livingArea' => '95', 'rooms' => '3', 'bedrooms' => '2', 'bathrooms' => '1', 'floor' => '2', 'yearBuilt' => '2015', 'amenities' => ['parking'],
        ]);
        self::assertResponseRedirects('/fr/my-listings/'.$id.'/edit/description');
        self::assertSame(95, (int) $this->cell('SELECT living_area FROM property WHERE id = :p', ['p' => $row['property_id']]));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM property_amenity pa JOIN amenity a ON a.id = pa.amenity_id WHERE pa.property_id = :p AND a.code = \'parking\'', ['p' => $row['property_id']]));

        // Etape 5 : description et prix (texte brut, mode de prix explicite, montant en dinars).
        $this->postStep($id, 'description', [
            'title' => 'Appartement S+2 lumineux aux Berges du Lac',
            'description' => "Appartement de 95 m² au deuxième étage, cuisine équipée.\nProche des commerces et des transports.",
            'priceMode' => 'fixed',
            'amount' => '385000',
        ]);
        self::assertResponseRedirects('/fr/my-listings/'.$id.'/edit/media');
        $row = $this->listingRow($id);
        self::assertSame('fixed', $row['price_mode']);
        self::assertSame(385_000_000, (int) $row['price_amount'], 'dinars saisis, millimes stockes (D11)');
        self::assertSame('TND', $row['price_currency']);
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM price_history WHERE listing_id = :l', ['l' => $id]), 'creation + un changement effectif');

        // Etape 6 : photos (envoi reel de deux JPEG).
        $page = $this->get('/fr/my-listings/'.$id.'/edit/media');
        self::assertStringContainsString($this->trans('wizard.media.empty'), $this->pageText());
        $this->uploadPhotos($id, [[ImageFixtures::jpeg(1400, 700), 'facade.jpg'], [ImageFixtures::jpegWithGps(1, 800, 600), 'salon.jpg']]);
        self::assertResponseRedirects('/fr/my-listings/'.$id.'/edit/media');
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('wizard.media.uploaded'), $this->flashText($page));
        self::assertCount(2, $page->filter('#media-list > li'));
        self::assertCount(1, $page->filter('#media-list [data-primary="true"]'), 'une seule photo principale');
        self::assertMatchesRegularExpression('#^/media/[0-9a-f-]{36}/thumb$#', (string) $page->filter('#media-list img')->first()->attr('src'));
        self::assertSame(2, $this->mediaCount($id));

        // Etape 7 : contact.
        $this->postStep($id, 'contact', ['contactName' => 'Alice Test', 'contactPhone' => '+216 20 123 456', 'contactEmail' => '']);
        self::assertResponseRedirects('/fr/my-listings/'.$id.'/edit/review');

        // Recapitulatif : tout est vert, rien ne manque.
        $page = $this->get('/fr/my-listings/'.$id.'/edit/review');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, $page->filter('#review-complete'));
        self::assertCount(0, $page->filter('#review-missing'));
        self::assertCount(0, $page->filter('#review-duplicate'));
        self::assertStringContainsString('Appartement S+2 lumineux aux Berges du Lac', $page->filter('#review-summary')->text());

        // Apercu public du brouillon : titre, prix, lieu ; adresse precise masquee ; coordonnees arrondies.
        $page = $this->get('/fr/my-listings/'.$id.'/preview');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('Appartement S+2 lumineux aux Berges du Lac', $page->filter('#preview-title')->text());
        self::assertStringContainsString('385', $page->filter('#preview-price')->text());
        self::assertStringContainsString('TND', $page->filter('#preview-price')->text());
        self::assertStringContainsString('Lac 1', $page->filter('#preview-place')->text());
        self::assertCount(0, $page->filter('#preview-address'), 'adresse precise masquee au public');
        self::assertStringNotContainsString('12 rue des Berges', $this->body());
        self::assertSame('36.83', $page->filter('#preview-coordinates')->attr('data-latitude'));
        self::assertCount(2, $page->filter('#preview-gallery img'));
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', $page->filter('meta[name="robots"]')->attr('content') ?? '');

        // Soumission.
        $page = $this->get('/fr/my-listings/'.$id.'/edit/review');
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertResponseRedirects('/fr/my-listings');
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('property.my.done.submit'), $this->flashText($page));
        self::assertSame('submitted', $this->statusOf($id));
        self::assertNotNull($this->listingRow($id)['submitted_at']);
        self::assertSame(1, $this->auditCount('property.listing.submit', $this->user(self::ALICE)->getId()->toRfc4122()));
        self::assertSame(['draft', 'submitted'], $this->statusTrail($id));
        self::assertSame($this->trans('listing.status.submitted'), trim($page->filter('li[data-listing="'.$id.'"] .badge')->first()->text()));

        // Soumise : plus modifiable (le brouillon est fige pendant le controle).
        $this->get('/fr/my-listings/'.$id.'/edit/description');
        self::assertResponseRedirects('/fr/my-listings');
        self::assertStringContainsString($this->trans('property.listing.content_locked'), $this->flashText($this->followAll()));

        // Moderation (service du Lot 2.A, sans ecran) : prise en charge puis demande de correction avec motif.
        $moderator = $this->user(self::MODERATOR);
        $moderation = static::getContainer()->get(ListingModerationService::class);
        $moderation->intake($this->listing($id));
        self::assertSame('in_moderation', $this->statusOf($id));
        $moderation->requestCorrection($listing = $this->listing($id), $moderator, 'Ajoutez une photo de la façade et précisez l’étage.', $listing->getVersion());

        // Le motif est visible dans "Mes annonces", avec les actions "corriger" et "resoumettre".
        $page = $this->get('/fr/my-listings');
        $item = $page->filter('li[data-listing="'.$id.'"]');
        self::assertSame($this->trans('listing.status.needs_correction'), trim($item->filter('.badge')->first()->text()));
        self::assertStringContainsString('Ajoutez une photo de la façade et précisez l’étage.', $item->filter('[data-reason]')->text());
        self::assertStringContainsString($this->trans('property.my.reason.needs_correction'), $item->filter('[data-reason]')->text());
        self::assertCount(1, $item->filter('a[data-action="submit"]'));
        self::assertSame($this->trans('property.my.action.resubmit'), trim($item->filter('a[data-action="submit"]')->text()));

        // Correction : le motif est rappele sur l'etape, le titre est modifie, la resoumission passe.
        $page = $this->get('/fr/my-listings/'.$id.'/edit/description');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('Ajoutez une photo de la façade', $page->filter('#moderation-reason')->text());
        $this->postStep($id, 'description', [
            'title' => 'Appartement S+2 lumineux, façade rénovée, Lac 1',
            'description' => "Appartement de 95 m² au deuxième étage, cuisine équipée.\nProche des commerces et des transports.",
            'priceMode' => 'fixed',
            'amount' => '385000',
        ]);
        self::assertResponseRedirects('/fr/my-listings/'.$id.'/edit/media');
        $page = $this->get('/fr/my-listings/'.$id.'/edit/review');
        self::assertSame($this->trans('wizard.review.resubmit'), trim($page->filter('#submit-form button')->text()));
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($id));
        self::assertSame(1, $this->auditCount('property.listing.resubmit'));

        // Publication par le moderateur.
        $moderation->intake($this->listing($id));
        $moderation->publish($listing = $this->listing($id), $this->user(self::MODERATOR), $listing->getVersion());
        $page = $this->get('/fr/my-listings');
        $item = $page->filter('li[data-listing="'.$id.'"]');
        self::assertSame($this->trans('listing.status.published'), trim($item->filter('.badge')->first()->text()));
        self::assertCount(0, $item->filter('[data-reason]'), 'le motif disparait une fois publiee');
        self::assertCount(0, $item->filter('a[data-action="submit"]'));
        self::assertSame(
            ['draft', 'submitted', 'in_moderation', 'needs_correction', 'submitted', 'in_moderation', 'published'],
            $this->statusTrail($id),
        );
        $row = $this->listingRow($id);
        self::assertNotNull($row['published_at']);
        self::assertNull($row['moderation_reason']);
        self::assertSame('Appartement S+2 lumineux, façade rénovée, Lac 1', $row['title']);
    }

    public function testARejectionWithItsReasonStaysVisibleAndOffersNoCorrection(): void
    {
        $id = $this->draftFor(self::ALICE);
        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings/'.$id.'/edit/review');
        $this->client->submit($page->filter('#submit-form')->form());
        self::assertSame('submitted', $this->statusOf($id));

        $moderation = static::getContainer()->get(ListingModerationService::class);
        $moderation->intake($this->listing($id));
        $moderation->reject($listing = $this->listing($id), $this->user(self::MODERATOR), 'Photos non conformes : coordonnées visibles sur les images.', $listing->getVersion());

        $page = $this->get('/fr/my-listings');
        $item = $page->filter('li[data-listing="'.$id.'"]');
        self::assertSame($this->trans('listing.status.rejected'), trim($item->filter('.badge')->first()->text()));
        self::assertStringContainsString('Photos non conformes : coordonnées visibles sur les images.', $item->filter('[data-reason]')->text());
        self::assertStringContainsString($this->trans('property.my.reason.rejected'), $item->filter('[data-reason]')->text());
        // Refusee : ni modification, ni resoumission ; archivage et duplication restent proposes.
        self::assertCount(0, $item->filter('a[data-action="submit"]'));
        self::assertCount(0, $item->filter('a.btn--secondary'));
        self::assertCount(1, $item->filter('button[data-action="archive"]'));
        self::assertCount(1, $item->filter('button[data-action="duplicate"]'));

        $this->get('/fr/my-listings/'.$id.'/edit/description');
        self::assertResponseRedirects('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$id)]);
        self::assertSame(422, $this->httpStatus(), 'resoumettre une annonce refusee est interdit');
        self::assertCount(1, $this->client->getCrawler()->filter('#submit-error'));
        self::assertSame('rejected', $this->statusOf($id));
    }

    private function listing(string $id): Listing
    {
        $listing = $this->em->find(Listing::class, Uuid::fromString($id));
        self::assertNotNull($listing);

        return $listing;
    }

    /**
     * @return list<string> etats successifs de l'historique, du plus ancien au plus recent
     */
    private function statusTrail(string $id): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT to_status FROM listing_status_history WHERE listing_id = :l ORDER BY occurred_at ASC, id ASC',
            ['l' => $id],
        ));
    }
}
