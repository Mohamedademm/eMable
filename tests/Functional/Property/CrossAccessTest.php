<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Domain\ListingTransition;
use Symfony\Component\Uid\Uuid;

/**
 * ACCES CROISES du parcours proprietaire (CONTRIBUTING : Voter teste en positif ET en negatif ; L2-b) : particulier B,
 * agence B, membre d'une autre agence, moderateur, anonyme, agent / assistant sans la permission, ancien membre.
 * Chaque requete refusee est rejouee avec un jeton CSRF VALIDE de la session de l'attaquant (c'est donc bien la barriere
 * d'acces qui refuse, pas le CSRF) et l'etat de la base est compare avant / apres.
 *
 * Convention : une annonce que l'on ne peut meme pas VOIR = 404 identique a "inconnue" ; visible mais sans droit = 403.
 */
final class CrossAccessTest extends PropertyWebTestCase
{
    /** Valeurs tirees a chaque test : la page d'erreur de debug (extraits de code) ne peut donc pas les contenir par hasard. */
    private string $secret;
    private string $pirate;

    private string $aliceDraft;
    private string $aliceSubmitted;
    private string $agencyDraft;
    private string $aliceMedia;
    private string $agencyMedia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = 'Secret '.bin2hex(random_bytes(5));
        $this->pirate = 'PIRATE'.bin2hex(random_bytes(5));
        $this->aliceDraft = $this->draftFor(self::ALICE, null, ['title' => $this->secret, 'price' => 111_000_000]);
        $this->aliceSubmitted = $this->draftFor(self::ALICE, null, ['title' => $this->secret.' soumise', 'price' => 222_000_000]);
        $this->transition($this->aliceSubmitted, ListingTransition::Submit, self::ALICE);
        $this->agencyDraft = $this->draftFor(self::A_AGENT, $this->agencyA, ['title' => $this->secret.' agence', 'price' => 333_000_000]);
        $this->aliceMedia = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $this->aliceDraft]);
        $this->agencyMedia = (string) $this->connection->fetchOne('SELECT id FROM listing_media WHERE listing_id = :l', ['l' => $this->agencyDraft]);
    }

    public function testOtherPeopleNeverSeeNorTouchAnIndividualsListing(): void
    {
        // Particulier B, agence B, membre de l'agence A (un bien de particulier n'appartient a aucune agence), moderateur.
        foreach ([self::BOB, self::B_MANAGER, self::A_MANAGER, self::A_OWNER, self::MODERATOR] as $email) {
            $this->actAs($email);
            foreach ([$this->aliceDraft, $this->aliceSubmitted] as $listing) {
                $this->assertEveryRequestIsRefused($listing, 404, $this->mediaOf($listing), $email);
            }
        }
    }

    public function testNonMembersNeverSeeNorTouchAnAgencyListing(): void
    {
        foreach ([self::ALICE, self::BOB, self::B_MANAGER, self::MODERATOR] as $email) {
            $this->actAs($email);
            $this->assertEveryRequestIsRefused($this->agencyDraft, 404, $this->agencyMedia, $email);
        }
    }

    public function testAnonymousVisitorsAreSentToTheLoginPage(): void
    {
        $this->anonymous();
        $before = $this->snapshot($this->aliceDraft);
        foreach ($this->requests($this->aliceDraft, $this->aliceMedia) as $label => [$method, $url, $params]) {
            $this->client->request($method, $url, $params);
            self::assertResponseRedirects('/fr/login', null, $label);
            self::assertStringNotContainsString($this->secret, $this->body(), $label);
        }
        foreach (['/fr/my-listings', '/fr/my-listings/new', '/fr/my-listings/new/type?operation=sale', '/fr/my-listings/new/location?operation=sale&type=apartment'] as $url) {
            $this->get($url);
            self::assertResponseRedirects('/fr/login', null, $url);
        }
        self::assertSame($before, $this->snapshot($this->aliceDraft));
    }

    public function testAnAssistantCanOnlyLookAtAnAgencyListing(): void
    {
        $this->actAs(self::A_ASSISTANT);

        // Lecture : l'apercu, oui (listing.view) ; tout le reste est refuse (403, la page existe pour elle).
        $page = $this->get('/fr/my-listings/'.$this->agencyDraft.'/preview');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString($this->secret.' agence', $page->filter('#preview-title')->text());

        $before = $this->snapshot($this->agencyDraft);
        foreach ($this->requests($this->agencyDraft, $this->agencyMedia) as $label => [$method, $url, $params]) {
            if ('GET preview' === $label) {
                continue;
            }
            $this->client->request($method, $url, $params);
            self::assertSame(403, $this->httpStatus(), 'assistant : '.$label);
        }
        self::assertSame($before, $this->snapshot($this->agencyDraft), 'rien n\'a change');

        // Creation dans l'agence : refusee aussi (pas de listing.create).
        $this->get('/fr/my-listings/new/type?operation=sale&scope='.$this->agencyA);
        self::assertSame(403, $this->httpStatus());
    }

    public function testAnAgentCanEditButNeitherSubmitNorArchiveNorCancel(): void
    {
        $this->actAs(self::A_AGENT);

        foreach (['type', 'location', 'details', 'description', 'media', 'contact', 'review'] as $step) {
            $this->get('/fr/my-listings/'.$this->agencyDraft.'/edit/'.$step);
            self::assertSame(200, $this->httpStatus(), 'agent peut ouvrir '.$step);
        }

        // Soumettre (listing.publish), annuler un brouillon / archiver / restaurer (listing.delete) : managers seulement.
        $before = $this->snapshot($this->agencyDraft);
        foreach (['submit', 'archive', 'delete', 'restore'] as $action) {
            $this->client->request('POST', '/fr/my-listings/'.$this->agencyDraft.'/'.$action, ['_token' => $this->token('listing_'.$action.'_'.$this->agencyDraft)]);
            self::assertSame(403, $this->httpStatus(), 'agent : '.$action);
        }
        self::assertSame($before, $this->snapshot($this->agencyDraft));
        self::assertSame('draft', $this->statusOf($this->agencyDraft));

        // Il peut modifier (positif) : le titre change en base.
        $this->postStep($this->agencyDraft, 'description', ['title' => 'Titre modifie par un agent', 'description' => 'Une description assez longue pour être valable.', 'priceMode' => 'on_request']);
        self::assertResponseRedirects();
        self::assertSame('Titre modifie par un agent', $this->listingRow($this->agencyDraft)['title']);

        // Et le manager, lui, soumet.
        $this->actAs(self::A_MANAGER);
        $this->client->request('POST', '/fr/my-listings/'.$this->agencyDraft.'/submit', ['_token' => $this->token('listing_submit_'.$this->agencyDraft)]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($this->agencyDraft));
    }

    public function testAFormerMemberLosesEveryAccessAtOnce(): void
    {
        $this->actAs(self::A_AGENT);
        $this->get('/fr/my-listings/'.$this->agencyDraft.'/edit/description');
        self::assertSame(200, $this->httpStatus());

        self::assertSame(1, $this->connection->executeStatement('DELETE FROM membership WHERE user_id = :u', ['u' => $this->user(self::A_AGENT)->getId()->toRfc4122()]));

        $this->assertEveryRequestIsRefused($this->agencyDraft, 404, $this->agencyMedia, 'ancien membre');
        self::assertNotContains($this->agencyDraft, $this->client->getCrawler()->filter('#my-listings > li')->each(static fn ($li): string => (string) $li->attr('data-listing')));
        // Meme en tant que proprietaire nominal du bien : l'agence l'a perdu (le bien est a l'agence).
        $this->get('/fr/my-listings');
        self::assertStringNotContainsString($this->secret.' agence', $this->body());
    }

    public function testNobodyCanCreateInAnotherAgencyNorForgeTheOwnerOrTheOrganization(): void
    {
        foreach ([self::BOB, self::B_MANAGER, self::MODERATOR] as $email) {
            $this->actAs($email);
            $this->get('/fr/my-listings/new/type?operation=sale&scope='.$this->agencyA);
            self::assertSame(403, $this->httpStatus(), $email);
            $before = [$this->listingCount(), $this->propertyCount()];
            $this->client->request('POST', '/fr/my-listings/new/location?operation=sale&type=apartment&scope='.$this->agencyA, ['location_form' => ['city' => 'tunis-ville', '_token' => $this->token('wizard_location')]]);
            self::assertSame(403, $this->httpStatus(), $email);
            self::assertSame($before, [$this->listingCount(), $this->propertyCount()]);
        }

        // Creation dans MON agence : le brouillon appartient a l'agence et a moi (pas a un identifiant du navigateur).
        $this->actAs(self::A_AGENT);
        $this->client->request('POST', '/fr/my-listings/new/location?operation=rent&type=apartment&scope='.$this->agencyA, ['location_form' => ['city' => 'tunis-ville', 'hideExactAddress' => '1', '_token' => $this->token('wizard_location')]]);
        self::assertResponseRedirects();
        $row = $this->listingRow($this->redirectedListingId());
        self::assertSame($this->agencyA, $row['organization_id']);
        self::assertSame($this->user(self::A_AGENT)->getId()->toRfc4122(), $row['owner_id']);
        self::assertSame('rent', $row['operation']);
        self::assertSame('draft', $row['status']);
    }

    // --- Aides -----------------------------------------------------------------------------

    /**
     * Rejoue TOUTES les requetes (lecture et ecriture) sur une annonce et exige le meme refus, sans fuite du titre ni
     * changement d'etat.
     */
    private function assertEveryRequestIsRefused(string $listing, int $expected, string $media, string $who): void
    {
        $before = $this->snapshot($listing);
        foreach ($this->requests($listing, $media) as $label => [$method, $url, $params]) {
            $this->client->request($method, $url, $params);
            self::assertSame($expected, $this->httpStatus(), $who.' : '.$label);
            self::assertStringNotContainsString($this->secret, $this->body(), $who.' : '.$label.' ne doit rien reveler');
        }
        self::assertSame($before, $this->snapshot($listing), $who.' : l\'etat de la base a change');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function requests(string $id, string $media): array
    {
        $base = '/fr/my-listings/'.$id;
        $good = ['title' => $this->pirate, 'description' => 'Une description pirate assez longue pour être valable.', 'priceMode' => 'on_request', '_token' => $this->token('wizard_description')];
        $requests = ['GET preview' => ['GET', $base.'/preview', []]];
        foreach (['type', 'location', 'details', 'description', 'media', 'contact', 'review'] as $step) {
            $requests['GET '.$step] = ['GET', $base.'/edit/'.$step, []];
        }
        $requests['POST description'] = ['POST', $base.'/edit/description', ['description_form' => $good]];
        $requests['POST contact'] = ['POST', $base.'/edit/contact', ['contact_form' => ['contactName' => $this->pirate, 'contactPhone' => '+21620000000', '_token' => $this->token('wizard_contact')]]];
        $requests['POST location'] = ['POST', $base.'/edit/location', ['location_form' => ['city' => 'sfax-ville', 'hideExactAddress' => '0', '_token' => $this->token('wizard_location')]]];
        $requests['POST type'] = ['POST', $base.'/edit/type', ['type_form' => ['type' => 'land', '_token' => $this->token('wizard_type')]]];
        $mediaToken = $this->token('listing_media_'.$id);
        $requests['POST media upload'] = ['POST', $base.'/media', ['_token' => $mediaToken]];
        foreach (['delete', 'primary', 'caption', 'up', 'down'] as $action) {
            $requests['POST media '.$action] = ['POST', $base.'/media/'.$media.'/'.$action, ['_token' => $mediaToken, 'caption' => $this->pirate]];
        }
        foreach (['submit', 'archive', 'delete', 'restore', 'duplicate'] as $action) {
            $requests['POST '.$action] = ['POST', $base.'/'.$action, ['_token' => $this->token('listing_'.$action.'_'.$id)]];
        }

        return $requests;
    }

    /** Jeton CSRF valide de la session courante (un visiteur anonyme n'a pas de session : jeton factice). */
    private function token(string $id): string
    {
        return null === $this->client->getCookieJar()->get('MOCKSESSID') ? 'visiteur-anonyme' : $this->csrfToken($id);
    }

    private function mediaOf(string $listing): string
    {
        return $listing === $this->aliceDraft ? $this->aliceMedia : (string) $this->connection->fetchOne('SELECT COALESCE(MIN(id::text), :none) FROM listing_media WHERE listing_id = :l', ['l' => $listing, 'none' => (string) Uuid::v7()]);
    }

    /**
     * Etat observable d'une annonce et du catalogue : doit etre identique avant / apres toute requete refusee.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $listing): array
    {
        $row = $this->listingRow($listing);

        return [
            'listing' => [$row['status'], $row['version'], $row['title'], $row['description'], $row['price_mode'], $row['price_amount'], $row['contact_name'], $row['updated_at']],
            'property' => $this->row('SELECT type_id, city_id, district_id, address_line, hide_exact_address, living_area, updated_at FROM property WHERE id = :p', ['p' => $row['property_id']]),
            'media' => $this->connection->fetchAllAssociative('SELECT id, position, is_primary, caption FROM listing_media WHERE listing_id = :l ORDER BY position', ['l' => $listing]),
            'counts' => [$this->listingCount(), $this->propertyCount(), $this->countRows('SELECT COUNT(*) FROM listing_media'), $this->countRows('SELECT COUNT(*) FROM audit_log')],
        ];
    }
}
