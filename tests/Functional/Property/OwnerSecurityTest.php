<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Securite du parcours : CSRF partout, aucune affectation en masse (statut / proprietaire / organisation / reference
 * ne viennent jamais du navigateur), texte brut echappe (stored XSS), liens externes refuses, brouillon automatique.
 */
final class OwnerSecurityTest extends PropertyWebTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->draftFor(self::ALICE);
        $this->actAs(self::ALICE);
    }

    public function testEveryStepFormRefusesAMissingOrForeignCsrfToken(): void
    {
        $before = $this->listingRow($this->id);
        $payloads = [
            'description' => ['title' => 'Titre pirate valable', 'description' => 'Description pirate assez longue pour être valable.', 'priceMode' => 'on_request'],
            'contact' => ['contactName' => 'Pirate', 'contactPhone' => '+21620999999'],
            'details' => ['livingArea' => '1234'],
            'location' => ['city' => 'sfax-ville'],
            'type' => ['type' => 'land'],
        ];
        foreach ($payloads as $step => $fields) {
            $name = self::FORM_NAMES[$step];
            foreach ([['no token', []], ['bad token', ['_token' => 'forge']], ['other form token', ['_token' => $this->csrfToken('listing_submit_'.$this->id)]]] as [$label, $token]) {
                $this->client->request('POST', '/fr/my-listings/'.$this->id.'/edit/'.$step, [$name => $token + $fields]);
                self::assertSame(422, $this->httpStatus(), $step.' / '.$label);
                self::assertStringContainsString($this->trans('form.csrf_invalid'), $this->pageText(), $step.' / '.$label);
            }
        }
        self::assertSame($before['title'], $this->listingRow($this->id)['title']);
        self::assertSame($before['version'], $this->listingRow($this->id)['version']);
        self::assertSame(90, (int) $this->cell('SELECT living_area FROM property WHERE id = :p', ['p' => $before['property_id']]));
    }

    public function testEveryActionAndMediaRouteRefusesAMissingOrForeignCsrfToken(): void
    {
        $media = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $this->id]);
        $before = [$this->listingRow($this->id)['version'], $this->mediaCount($this->id), $this->listingCount()];
        $routes = [];
        foreach (['submit', 'archive', 'delete', 'restore', 'duplicate'] as $action) {
            $routes[] = '/fr/my-listings/'.$this->id.'/'.$action;
        }
        $routes[] = '/fr/my-listings/'.$this->id.'/media';
        foreach (['delete', 'primary', 'caption', 'up', 'down'] as $action) {
            $routes[] = '/fr/my-listings/'.$this->id.'/media/'.$media.'/'.$action;
        }
        foreach ($routes as $url) {
            $this->client->request('POST', $url);
            self::assertSame(403, $this->httpStatus(), $url.' sans jeton');
            $this->client->request('POST', $url, ['_token' => 'forge']);
            self::assertSame(403, $this->httpStatus(), $url.' jeton forge');
            // Le jeton d'une autre annonce ne vaut pas pour celle-ci.
            $other = $this->draftFor(self::ALICE, null, ['photo' => false, 'price' => 555_000_000 + \strlen($url)]);
            $this->client->request('POST', $url, ['_token' => $this->csrfToken('listing_submit_'.$other)]);
            self::assertSame(403, $this->httpStatus(), $url.' jeton d\'une autre annonce');
        }
        self::assertSame($before, [$this->listingRow($this->id)['version'], $this->mediaCount($this->id), $this->listingCount() - \count($routes)]);
        self::assertSame('draft', $this->statusOf($this->id));
    }

    public function testStatusOwnerOrganizationAndReferenceCanNeverBeSetFromTheBrowser(): void
    {
        $before = $this->listingRow($this->id);
        $bob = $this->user(self::BOB)->getId()->toRfc4122();
        $forged = ['status' => 'published', 'owner' => $bob, 'organization' => $this->agencyB, 'reference' => 'EM-1999-000001', 'version' => '99', 'published_at' => '2020-01-01'];

        // Etapes : un champ en trop invalide TOUT l'envoi (rien n'est enregistre, meme les champs valides).
        $page = $this->postStep($this->id, 'description', [
            'title' => 'Titre accepte seulement sans triche', 'description' => 'Description assez longue pour être valable ici.', 'priceMode' => 'on_request',
        ] + $forged);
        self::assertSame(422, $this->httpStatus());
        self::assertStringContainsString('champs', mb_strtolower($this->pageText()), 'message "champs supplementaires" affiche');
        $after = $this->listingRow($this->id);
        foreach (['status', 'reference', 'owner_id', 'organization_id', 'version', 'title', 'published_at'] as $column) {
            self::assertSame($before[$column], $after[$column], $column);
        }
        $this->postStep($this->id, 'contact', ['contactName' => 'X', 'contactPhone' => '+21620123456', 'owner' => $bob]);
        self::assertSame(422, $this->httpStatus());
        $this->postStep($this->id, 'location', ['city' => 'tunis-ville', 'organization' => $this->agencyB]);
        self::assertSame(422, $this->httpStatus());

        // Creation : parametres d'URL et de formulaire parasites ignores ou refuses ; proprietaire = moi, sans agence, brouillon.
        $query = 'operation=sale&scope=me&type=apartment&owner='.$bob.'&organization='.$this->agencyB.'&status=published&reference=EM-1999-000002';
        $page = $this->get('/fr/my-listings/new/location?'.$query);
        self::assertSame(200, $this->httpStatus());
        $token = $page->filter('input[name="location_form[_token]"]')->attr('value');
        $this->client->request('POST', '/fr/my-listings/new/location?'.$query, ['location_form' => ['_token' => $token, 'city' => 'tunis-ville', 'status' => 'published', 'owner' => $bob]]);
        self::assertSame(422, $this->httpStatus(), 'champs de formulaire en trop : rien n\'est cree');
        $count = $this->listingCount();
        $this->client->request('POST', '/fr/my-listings/new/location?'.$query, ['location_form' => ['_token' => $token, 'city' => 'tunis-ville']]);
        self::assertResponseRedirects();
        self::assertSame($count + 1, $this->listingCount());
        $created = $this->listingRow($this->redirectedListingId());
        self::assertSame('draft', $created['status']);
        self::assertSame($this->user(self::ALICE)->getId()->toRfc4122(), $created['owner_id']);
        self::assertNull($created['organization_id']);
        self::assertNotSame('EM-1999-000002', $created['reference']);
        self::assertMatchesRegularExpression('/^EM-\d{4}-\d{6}$/', (string) $created['reference']);

        // Aucune des pages du parcours ne contient de champ "statut", "proprietaire" ou "organisation".
        foreach (['/fr/my-listings/new', '/fr/my-listings/'.$this->id.'/edit/description', '/fr/my-listings/'.$this->id.'/edit/location', '/fr/my-listings/'.$this->id.'/edit/review'] as $url) {
            $page = $this->get($url);
            $names = $page->filter('input, select, textarea')->each(static fn (Crawler $n): string => (string) $n->attr('name'));
            foreach ($names as $name) {
                self::assertDoesNotMatchRegularExpression('/(^|\[)(status|owner|organization|reference|version)(\]|$)/', $name, $url);
            }
        }
    }

    public function testHostileTextIsStoredAsPlainTextAndAlwaysEscaped(): void
    {
        $xss = '<script>alert(1)</script><img src=x onerror=alert(2)>';
        $title = '"><svg onload=alert(3)> Joli appartement';
        $this->postStep($this->id, 'description', ['title' => $title, 'description' => $xss.' Description assez longue pour être valable.', 'priceMode' => 'on_request']);
        self::assertResponseRedirects();
        $this->postStep($this->id, 'contact', ['contactName' => '<b onmouseover=alert(4)>Alice</b>', 'contactPhone' => '+21620123456']);
        self::assertResponseRedirects();
        $media = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $this->id]);
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/media/'.$media.'/caption', ['_token' => $this->tokenIn($page, '#media-upload-form'), 'caption' => '<i onclick=alert(5)>Salon</i>']);

        $row = $this->listingRow($this->id);
        self::assertSame($title, $row['title'], 'texte brut stocke tel quel (pas de nettoyage hasardeux)');
        self::assertStringContainsString($xss, (string) $row['description']);

        $pages = [
            'apercu' => '/fr/my-listings/'.$this->id.'/preview',
            'liste' => '/fr/my-listings',
            'recapitulatif' => '/fr/my-listings/'.$this->id.'/edit/review',
            'description' => '/fr/my-listings/'.$this->id.'/edit/description',
            'contact' => '/fr/my-listings/'.$this->id.'/edit/contact',
            'photos' => '/fr/my-listings/'.$this->id.'/edit/media',
        ];
        foreach ($pages as $label => $url) {
            $this->get($url);
            self::assertSame(200, $this->httpStatus(), $label);
            $html = $this->body();
            foreach (['<script>alert', '<img src=x', '<svg onload', '<b onmouseover', '<i onclick'] as $needle) {
                self::assertStringNotContainsString($needle, $html, $label.' : '.$needle.' ne doit jamais etre rendu tel quel');
            }
        }
        $page = $this->get('/fr/my-listings/'.$this->id.'/preview');
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->body());
        self::assertStringContainsString($xss.' Description', html_entity_decode($page->filter('#preview-description')->html()), 'le texte reste lisible, en clair');
        self::assertCount(0, $page->filter('#preview-description script, #preview-description img'));
        self::assertSame($title, $page->filter('#preview-title')->text());
    }

    public function testExternalLinksAreRefusedBeforeSubmission(): void
    {
        foreach (['Visitez https://exemple.test pour plus de photos', 'Voir www.exemple.test', 'Contact: moi@exemple.com sur exemple.com', 'ftp://exemple.test/doc'] as $bad) {
            $this->postStep($this->id, 'description', ['title' => 'Titre propre et assez long', 'description' => $bad.' Description assez longue pour être valable.', 'priceMode' => 'on_request']);
            self::assertResponseRedirects(null, null, $bad);
            $this->client->request('POST', '/fr/my-listings/'.$this->id.'/submit', ['_token' => $this->csrfToken('listing_submit_'.$this->id)]);
            self::assertSame(422, $this->httpStatus(), $bad);
            self::assertCount(1, $this->client->getCrawler()->filter('li[data-missing="external_links"]'), $bad);
            self::assertSame('draft', $this->statusOf($this->id));
        }
    }

    public function testAutosaveSavesValidDataAndRefusesInvalidDataWithoutWriting(): void
    {
        $history = $this->countRows('SELECT COUNT(*) FROM price_history WHERE listing_id = :l', ['l' => $this->id]);
        $valid = ['title' => 'Titre enregistre automatiquement', 'description' => 'Description enregistree automatiquement, assez longue.', 'priceMode' => 'fixed', 'amount' => '412500.500'];
        $this->postStep($this->id, 'description', $valid, true);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(['saved' => true], json_decode($this->body(), true));
        $row = $this->listingRow($this->id);
        self::assertSame('Titre enregistre automatiquement', $row['title']);
        self::assertSame(412_500_500, (int) $row['price_amount'], '412500.500 TND = 412 500 500 millimes');
        self::assertSame('draft', $row['status'], 'le brouillon automatique ne change jamais le statut');
        self::assertSame($history + 1, $this->countRows('SELECT COUNT(*) FROM price_history WHERE listing_id = :l', ['l' => $this->id]));

        // Donnees invalides : 422 JSON, rien n'est ecrit (le serveur ne "devine" jamais).
        $version = $this->listingRow($this->id)['version'];
        $this->postStep($this->id, 'description', ['title' => '', 'description' => 'x', 'priceMode' => 'fixed', 'amount' => 'abc'], true);
        self::assertSame(422, $this->httpStatus());
        self::assertSame(['saved' => false], json_decode($this->body(), true));
        self::assertSame($version, $this->listingRow($this->id)['version']);
        self::assertSame('Titre enregistre automatiquement', $this->listingRow($this->id)['title']);

        // Sans jeton valide : refuse aussi.
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/edit/description', ['description_form' => $valid], [], ['HTTP_X_AUTOSAVE' => '1']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame(['saved' => false], json_decode($this->body(), true));

        // Le formulaire est branche sur le controleur Stimulus (textes d'etat traduits fournis par le gabarit).
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/description');
        $form = $page->filter('#wizard-form');
        self::assertSame('autosave', $form->attr('data-controller'));
        self::assertSame($this->trans('wizard.autosave.saved'), $form->attr('data-autosave-saved-text-value'));
        self::assertSame($this->trans('wizard.autosave.error'), $form->attr('data-autosave-error-text-value'));
        self::assertCount(1, $page->filter('#autosave-status[role="status"][data-autosave-target="status"]'));
        // Autosave ne rend JAMAIS un acces : un autre utilisateur est refuse comme partout.
        $this->actAs(self::BOB);
        $this->client->request('POST', '/fr/my-listings/'.$this->id.'/edit/description', ['description_form' => $valid], [], ['HTTP_X_AUTOSAVE' => '1']);
        self::assertSame(404, $this->httpStatus());
    }

    public function testAPhotoUploadNeverTrustsTheFileName(): void
    {
        $this->uploadPhotos($this->id, [[ImageFixtures::jpeg(300, 200), '../../../etc/passwd<script>.php.jpg']]);
        $key = (string) $this->connection->fetchOne('SELECT file_key FROM listing_media WHERE listing_id = :l ORDER BY created_at DESC LIMIT 1', ['l' => $this->id]);
        self::assertMatchesRegularExpression('#^[0-9a-f]{2}/[0-9a-f]{32}$#', $key, 'cle aleatoire, jamais derivee du nom envoye');
        $page = $this->get('/fr/my-listings/'.$this->id.'/edit/media');
        self::assertStringNotContainsString('passwd', $this->body());
        self::assertStringNotContainsString('<script>', $this->body());
        unset($page);
    }
}
