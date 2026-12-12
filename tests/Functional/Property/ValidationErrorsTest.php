<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Application\ListingService;
use App\Property\Application\PropertyService;
use App\Property\Domain\City;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PropertyType;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Erreurs PAR CHAMP : chaque etape refuse une saisie invalide (422, message traduit rattache au champ, aria-invalid),
 * sans rien modifier en base ; la soumission d'une annonce incomplete liste chaque manque avec le lien de l'etape.
 */
final class ValidationErrorsTest extends PropertyWebTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->draftFor(self::ALICE, null, ['photo' => false]);
        $this->actAs(self::ALICE);
    }

    public function testLocationErrorsAreShownOnTheirFieldAndNothingIsSaved(): void
    {
        $before = $this->row('SELECT city_id, district_id, latitude, longitude, updated_at FROM property WHERE id = :p', ['p' => $this->listingRow($this->id)['property_id']]);

        // Quartier d'une autre ville, longitude sans latitude : deux erreurs, chacune sur son champ.
        $page = $this->postStep($this->id, 'location', [
            'city' => 'tunis-ville', 'district' => 'ariana-ennasr', 'addressLine' => '', 'latitude' => '', 'longitude' => '10.2', 'hideExactAddress' => '1',
        ]);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'location_form_district', $this->trans('property.location.district_outside_city'));
        $this->assertFieldError($page, 'location_form_latitude', $this->trans('property.location.invalid_coordinates'));
        self::assertCount(0, $page->filter('#location_form_longitude_error'), 'la longitude, valide, n\'est pas signalee');
        self::assertCount(0, $page->filter('#location_form_city_error'), 'la ville, valide, n\'est pas signalee');

        // Ville absente et coordonnee hors limites.
        $page = $this->postStep($this->id, 'location', ['city' => '', 'latitude' => '95', 'longitude' => '10.2']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'location_form_city', $this->trans('identity.validation.required'));
        $this->assertFieldError($page, 'location_form_latitude', $this->trans('property.location.invalid_coordinates'));

        // Ville inconnue : le formulaire refuse un code hors du referentiel.
        $page = $this->postStep($this->id, 'location', ['city' => 'atlantide']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'location_form_city', $this->trans('identity.validation.choice'));

        self::assertSame($before, $this->row('SELECT city_id, district_id, latitude, longitude, updated_at FROM property WHERE id = :p', ['p' => $this->listingRow($this->id)['property_id']]));
    }

    public function testDetailsErrorsAreShownOnTheirFieldAndNothingIsSaved(): void
    {
        $propertyId = $this->listingRow($this->id)['property_id'];
        $before = $this->row('SELECT living_area, rooms, floor FROM property WHERE id = :p', ['p' => $propertyId]);

        $page = $this->postStep($this->id, 'details', ['livingArea' => '0', 'rooms' => 'abc', 'floor' => '999', 'yearBuilt' => '1500']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'details_form_livingArea', $this->trans('wizard.validation.out_of_range'));
        $this->assertFieldError($page, 'details_form_rooms', $this->trans('wizard.validation.number'));
        $this->assertFieldError($page, 'details_form_floor', $this->trans('wizard.validation.out_of_range'));
        $this->assertFieldError($page, 'details_form_yearBuilt', $this->trans('wizard.validation.out_of_range'));
        // Les valeurs saisies sont reaffichees (rien n'est perdu).
        self::assertSame('0', $page->filter('#details_form_livingArea')->attr('value'));

        self::assertSame($before, $this->row('SELECT living_area, rooms, floor FROM property WHERE id = :p', ['p' => $propertyId]));
    }

    public function testDescriptionAndPriceErrorsAreShownOnTheirFieldAndNothingIsSaved(): void
    {
        $before = $this->listingRow($this->id);
        $good = ['title' => 'Un titre valable pour une annonce', 'description' => 'Une description assez longue pour être valable.'];

        // Prix fixe sans montant ; montant mal forme ; montant nul.
        $page = $this->postStep($this->id, 'description', $good + ['priceMode' => 'fixed', 'amount' => '']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'description_form_amount', $this->trans('identity.validation.required'));

        foreach (['12,5', '1e6', '-5', '1.2345', '0', 'abc'] as $bad) {
            $page = $this->postStep($this->id, 'description', $good + ['priceMode' => 'fixed', 'amount' => $bad]);
            self::assertSame(422, $this->httpStatus(), 'montant '.$bad);
            $this->assertFieldError($page, 'description_form_amount', $this->trans('wizard.validation.amount'));
        }

        // Titre vide, description vide, titre trop long.
        $page = $this->postStep($this->id, 'description', ['title' => '', 'description' => '', 'priceMode' => 'on_request']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'description_form_title', $this->trans('identity.validation.required'));
        $this->assertFieldError($page, 'description_form_description', $this->trans('identity.validation.required'));
        $page = $this->postStep($this->id, 'description', ['title' => str_repeat('a', 161), 'description' => 'x', 'priceMode' => 'on_request']);
        $this->assertFieldError($page, 'description_form_title', $this->trans('identity.validation.too_long'));

        // Caractere de controle : refuse par le DOMAINE, rattache au champ (aucun message technique).
        $page = $this->postStep($this->id, 'description', ['title' => "Titre avec\x07 cloche", 'description' => 'Une description assez longue pour être valable.', 'priceMode' => 'on_request']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'description_form_title', $this->trans('property.listing.text_invalid'));
        self::assertStringNotContainsString('Invalid text', $this->body());

        // Mode de prix inconnu.
        $page = $this->postStep($this->id, 'description', $good + ['priceMode' => 'gratuit-peut-etre']);
        self::assertSame(422, $this->httpStatus());

        self::assertSame($before['title'], $this->listingRow($this->id)['title']);
        self::assertSame($before['price_mode'], $this->listingRow($this->id)['price_mode']);
        self::assertSame($before['price_amount'], $this->listingRow($this->id)['price_amount']);
        self::assertSame($before['version'], $this->listingRow($this->id)['version'], 'aucune ecriture');
    }

    public function testARentalNeedsAPeriodWhenThePriceIsFixed(): void
    {
        $rent = $this->draftFor(self::ALICE, null, ['operation' => Operation::Rent, 'photo' => false]);
        $good = ['title' => 'Un titre valable pour une annonce', 'description' => 'Une description assez longue pour être valable.', 'priceMode' => 'fixed', 'amount' => '900'];

        $page = $this->postStep($rent, 'description', $good + ['rentPeriod' => '']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'description_form_rentPeriod', $this->trans('identity.validation.required'));

        $page = $this->postStep($rent, 'description', $good + ['rentPeriod' => 'month']);
        self::assertResponseRedirects();
        $row = $this->listingRow($rent);
        self::assertSame('month', $row['rent_period']);
        self::assertSame(900_000, (int) $row['price_amount']);

        // Une vente n'a pas de champ "periode" : un envoi forge est refuse (champ supplementaire).
        $this->postStep($this->id, 'description', ['title' => 'Un titre valable pour une annonce', 'description' => 'Une description assez longue pour être valable.', 'priceMode' => 'fixed', 'amount' => '100000', 'rentPeriod' => 'month']);
        self::assertSame(422, $this->httpStatus());
        self::assertNull($this->listingRow($this->id)['rent_period']);
    }

    public function testContactErrorsAreShownOnTheirField(): void
    {
        $page = $this->postStep($this->id, 'contact', ['contactName' => '', 'contactPhone' => 'appelez-moi', 'contactEmail' => 'pas-un-email']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'contact_form_contactPhone', $this->trans('wizard.validation.phone'));
        $this->assertFieldError($page, 'contact_form_contactEmail', $this->trans('identity.validation.email'));

        $page = $this->postStep($this->id, 'contact', ['contactName' => str_repeat('n', 121), 'contactPhone' => '+21620123456', 'contactEmail' => '']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'contact_form_contactName', $this->trans('identity.validation.too_long'));
    }

    public function testAnUnknownPropertyTypeIsRefused(): void
    {
        $before = $this->row('SELECT type_id FROM property WHERE id = :p', ['p' => $this->listingRow($this->id)['property_id']]);
        $page = $this->postStep($this->id, 'type', ['type' => 'chateau-hante']);
        self::assertSame(422, $this->httpStatus());
        $this->assertFieldError($page, 'type_form_type', $this->trans('identity.validation.choice'));
        self::assertSame($before, $this->row('SELECT type_id FROM property WHERE id = :p', ['p' => $this->listingRow($this->id)['property_id']]));
    }

    public function testSubmittingAnIncompleteListingIsRefusedWithEveryMissingFieldAndNothingChanges(): void
    {
        $id = $this->bareDraft();
        $before = $this->listingRow($id);

        $page = $this->get('/fr/my-listings/'.$id.'/edit/review');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, $page->filter('#review-missing'));
        $this->client->submit($page->filter('#submit-form')->form());

        self::assertSame(422, $this->httpStatus());
        $page = $this->client->getCrawler();
        $missing = $page->filter('#review-missing li')->each(static fn (Crawler $li): string => (string) $li->attr('data-missing'));
        sort($missing);
        self::assertSame(['area', 'contact', 'description', 'media', 'rooms', 'title'], $missing);
        // Un lien vers l'etape a corriger pour chaque manque, et le texte traduit du manque.
        self::assertSame('/fr/my-listings/'.$id.'/edit/description', $page->filter('li[data-missing="title"] a')->attr('href'));
        self::assertSame('/fr/my-listings/'.$id.'/edit/details', $page->filter('li[data-missing="area"] a')->attr('href'));
        self::assertSame('/fr/my-listings/'.$id.'/edit/contact', $page->filter('li[data-missing="contact"] a')->attr('href'));
        self::assertSame('/fr/my-listings/'.$id.'/edit/media', $page->filter('li[data-missing="media"] a')->attr('href'));
        self::assertStringContainsString($this->trans('wizard.missing.title'), $page->filter('li[data-missing="title"]')->text());
        self::assertStringContainsString($this->trans('wizard.missing.media'), $page->filter('li[data-missing="media"]')->text());

        // Rien n'a change : meme statut, meme version, aucune ligne d'historique ni d'audit de soumission.
        $after = $this->listingRow($id);
        self::assertSame('draft', $after['status']);
        self::assertSame($before['version'], $after['version']);
        self::assertNull($after['submitted_at']);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM listing_status_history WHERE listing_id = :l', ['l' => $id]));
        self::assertSame(0, $this->auditCount('property.listing.submit'));
    }

    public function testAnExternalLinkInTheTextIsRefusedAtSubmission(): void
    {
        $id = $this->draftFor(self::ALICE, null, ['title' => 'Voir toutes les photos sur www.exemple.com']);
        $this->client->request('POST', '/fr/my-listings/'.$id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$id)]);
        self::assertSame(422, $this->httpStatus());
        $page = $this->client->getCrawler();
        self::assertCount(1, $page->filter('li[data-missing="external_links"]'));
        self::assertStringContainsString($this->trans('wizard.missing.external_links'), $page->filter('li[data-missing="external_links"]')->text());
        self::assertSame('draft', $this->statusOf($id));
    }

    public function testATamperedCreationRequestIsRefusedOrSentBackToItsStep(): void
    {
        // Operation inconnue -> retour a l'etape 1 ; type inconnu -> retour a l'etape 2 ; rien n'est cree.
        $this->get('/fr/my-listings/new/type?operation=echange&scope=me');
        self::assertResponseRedirects('/fr/my-listings/new');
        $this->get('/fr/my-listings/new/location?operation=sale&scope=me&type=chateau');
        self::assertResponseRedirects('/fr/my-listings/new/type?operation=sale&scope=me');
        $this->get('/fr/my-listings/new/location?operation=sale&scope=me');
        self::assertResponseRedirects('/fr/my-listings/new/type?operation=sale&scope=me');

        // Espace qui n'est pas le mien (agence A pour alice, ou identifiant invente) : 403.
        $this->get('/fr/my-listings/new/type?operation=sale&scope='.$this->agencyA);
        self::assertSame(403, $this->httpStatus());
        $this->get('/fr/my-listings/new/type?operation=sale&scope=00000000-0000-0000-0000-000000000000');
        self::assertSame(403, $this->httpStatus());

        $before = [$this->listingCount(), $this->propertyCount()];
        $this->client->request('POST', '/fr/my-listings/new/location?operation=sale&scope='.$this->agencyA.'&type=apartment', ['location_form' => ['city' => 'tunis-ville', '_token' => 'x']]);
        self::assertSame(403, $this->httpStatus());
        self::assertSame($before, [$this->listingCount(), $this->propertyCount()]);
    }

    /**
     * Brouillon nu : bien sans surface ni pieces, titre court, description courte, sans contact ni photo.
     */
    private function bareDraft(): string
    {
        $container = static::getContainer();
        $alice = $this->user(self::ALICE);
        $type = $this->em->getRepository(PropertyType::class)->findOneBy(['code' => 'apartment']);
        $city = $this->em->getRepository(City::class)->findOneBy(['code' => 'tunis-ville']);
        self::assertNotNull($type);
        self::assertNotNull($city);
        $property = $container->get(PropertyService::class)->create($alice, null, $type, $city);
        $listing = $container->get(ListingService::class)->createDraft($alice, $property, Operation::Sale, 'Maison', 'Courte', Price::onRequest());

        return $listing->getId()->toRfc4122();
    }

    private function assertFieldError(Crawler $page, string $fieldId, string $message): void
    {
        $error = $page->filter('#'.$fieldId.'_error');
        self::assertCount(1, $error, 'erreur absente du champ '.$fieldId);
        self::assertStringContainsString($message, trim($error->text()));
        // Champ simple : aria-invalid ; groupe de choix (radio) : le fieldset est relie a son erreur (aria-describedby).
        $input = $page->filter('#'.$fieldId);
        $group = $page->filter('fieldset[aria-describedby~="'.$fieldId.'_error"]');
        self::assertTrue(
            'true' === $input->attr('aria-invalid') || 1 === $group->count(),
            $fieldId.' doit etre aria-invalid ou son groupe relie a l\'erreur',
        );
    }
}
