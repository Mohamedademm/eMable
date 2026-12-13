<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * Actions du proprietaire sur annonce publiee (L3-m) : reserver, liberer / annuler la reservation, vendue / louee,
 * renouveler. Tout passe par OwnerListingActions -> ListingTransitionService (Voter, etat, audit) ; ici on verifie ce que
 * voit et obtient l'utilisateur (pages et statuts en base), jamais seulement un code HTTP.
 */
final class OwnerListingActionsTest extends PropertyWebTestCase
{
    private const ALL = ['reserve', 'release_reservation', 'cancel_reservation', 'mark_sold', 'mark_rented', 'renew'];

    public function testTheOwnerReservesThenSellsAPublishedListing(): void
    {
        $id = $this->published(self::ALICE);
        $this->actAs(self::ALICE);

        $page = $this->get('/fr/my-listings');
        $item = $page->filter('li[data-listing="'.$id.'"]');
        self::assertSame(['reserve', 'mark_sold'], $this->offered($item), 'une vente publiee : reserver ou vendre (ni louer, ni renouveler)');

        $this->client->request('POST', '/fr/my-listings/'.$id.'/reserve', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$id.'"] form[action$="/reserve"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('reserved', $this->statusOf($id));

        $page = $this->get('/fr/my-listings');
        self::assertSame(['release_reservation', 'mark_sold', 'cancel_reservation'], $this->offered($page->filter('li[data-listing="'.$id.'"]')));
        $this->client->request('POST', '/fr/my-listings/'.$id.'/release_reservation', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$id.'"] form[action$="/release_reservation"]')]);
        self::assertSame('published', $this->statusOf($id), 'liberer remet l\'annonce en ligne');

        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$id.'/mark_sold', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$id.'"] form[action$="/mark_sold"]')]);
        self::assertSame('sold', $this->statusOf($id));
        self::assertSame(['draft', 'submitted', 'in_moderation', 'published', 'reserved', 'published', 'sold'], array_map('strval', $this->connection->fetchFirstColumn('SELECT to_status FROM listing_status_history WHERE listing_id = :l ORDER BY occurred_at ASC, id ASC', ['l' => $id])));
        self::assertSame(1, (int) $this->cell("SELECT COUNT(*) FROM audit_log WHERE action = 'property.listing.mark_sold' AND subject_id = :id", ['id' => $id]));
        self::assertSame([], $this->offered($this->get('/fr/my-listings')->filter('li[data-listing="'.$id.'"]')), 'vendue : plus aucune action de vie courante');
    }

    public function testMarkSoldRequiresOwnerAndPublishedStatus(): void
    {
        $sale = $this->published(self::ALICE);
        $rent = $this->published(self::ALICE, ['operation' => Operation::Rent, 'price' => 900_000, 'title' => 'Location au Lac']);
        $draft = $this->draftFor(self::ALICE, null, ['price' => 130_000_000]);
        $this->actAs(self::ALICE);

        // Pas d'etat publie : refuse sans changement.
        $this->client->request('POST', '/fr/my-listings/'.$draft.'/mark_sold', ['_token' => $this->csrfToken('listing_mark_sold_'.$draft)]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('draft', $this->statusOf($draft));

        // "Vendue" sur une location : refuse (operation), "louee" sur une vente aussi.
        $this->client->request('POST', '/fr/my-listings/'.$rent.'/mark_sold', ['_token' => $this->csrfToken('listing_mark_sold_'.$rent)]);
        self::assertSame('published', $this->statusOf($rent));
        $this->client->request('POST', '/fr/my-listings/'.$sale.'/mark_rented', ['_token' => $this->csrfToken('listing_mark_rented_'.$sale)]);
        self::assertSame('published', $this->statusOf($sale));
        $this->client->request('POST', '/fr/my-listings/'.$rent.'/mark_rented', ['_token' => $this->csrfToken('listing_mark_rented_'.$rent)]);
        self::assertSame('rented', $this->statusOf($rent));

        // Un tiers (autre particulier) : 404 comme pour toute annonce privee, rien ne change ; anonyme : connexion.
        $this->actAs(self::BOB);
        $this->client->request('POST', '/fr/my-listings/'.$sale.'/mark_sold', ['_token' => $this->csrfToken('listing_mark_sold_'.$sale)]);
        self::assertSame(404, $this->httpStatus());
        self::assertSame('published', $this->statusOf($sale));
        $this->anonymous();
        $this->client->request('POST', '/fr/my-listings/'.$sale.'/mark_sold', ['_token' => 'x']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('published', $this->statusOf($sale));
    }

    public function testAThirdPartyCannotReserveAnotherUsersListing(): void
    {
        $alice = $this->published(self::ALICE);
        $agency = $this->published(self::A_MANAGER, ['title' => 'Bureau de l’agence A', 'price' => 310_000_000], $this->agencyA);

        // Jeton valide pour l'attaquant : seul le Voter l'arrete.
        foreach ([self::BOB, self::B_MANAGER, self::MODERATOR] as $email) {
            $this->actAs($email);
            foreach ([$alice, $agency] as $id) {
                foreach (['reserve', 'mark_sold', 'cancel_reservation'] as $action) {
                    $this->client->request('POST', '/fr/my-listings/'.$id.'/'.$action, ['_token' => $this->csrfToken('listing_'.$action.'_'.$id)]);
                    self::assertSame(404, $this->httpStatus(), $email.' '.$action);
                    self::assertSame('published', $this->statusOf($id), $email.' '.$action);
                }
            }
        }

        // Un membre de l'agence A en lecture seule (assistant) voit l'annonce mais ne peut pas la reserver : 403.
        $this->actAs(self::A_ASSISTANT);
        self::assertSame([], $this->offered($this->get('/fr/my-listings')->filter('li[data-listing="'.$agency.'"]')));
        $this->client->request('POST', '/fr/my-listings/'.$agency.'/reserve', ['_token' => $this->csrfToken('listing_reserve_'.$agency)]);
        self::assertSame(403, $this->httpStatus());
        self::assertSame('published', $this->statusOf($agency));

        // L'agent peut reserver (listing.update) mais pas renouveler (listing.publish = manager).
        $this->actAs(self::A_AGENT);
        self::assertSame(['reserve', 'mark_sold'], $this->offered($this->get('/fr/my-listings')->filter('li[data-listing="'.$agency.'"]')));
        $this->client->request('POST', '/fr/my-listings/'.$agency.'/reserve', ['_token' => $this->csrfToken('listing_reserve_'.$agency)]);
        self::assertSame('reserved', $this->statusOf($agency));
        $this->transition($agency, ListingTransition::ReleaseReservation, self::A_MANAGER);
        $this->transition($agency, ListingTransition::Expire, null);
        self::assertSame([], $this->offered($this->get('/fr/my-listings')->filter('li[data-listing="'.$agency.'"]')), 'l\'agent ne se voit pas proposer le renouvellement');
        $this->client->request('POST', '/fr/my-listings/'.$agency.'/renew', ['_token' => $this->csrfToken('listing_renew_'.$agency)]);
        self::assertSame(403, $this->httpStatus());
        self::assertSame('expired', $this->statusOf($agency));
    }

    public function testRenewRequiresAPhoto(): void
    {
        $id = $this->published(self::ALICE);
        $this->transition($id, ListingTransition::Expire, null);
        // Aucune photo (donnee alteree : l'interface ne le permet pas) : les medias sont mis de cote sur un autre brouillon.
        $parking = $this->draftFor(self::ALICE, null, ['photo' => false, 'price' => 120_000_000]);
        $this->connection->executeStatement('UPDATE listing_media SET listing_id = :parking WHERE listing_id = :id', ['parking' => $parking, 'id' => $id]);
        $this->actAs(self::ALICE);

        $page = $this->get('/fr/my-listings');
        self::assertSame(['renew'], $this->offered($page->filter('li[data-listing="'.$id.'"]')));
        $this->client->request('POST', '/fr/my-listings/'.$id.'/renew', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$id.'"] form[action$="/renew"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('expired', $this->statusOf($id), 'sans photo : pas de renouvellement');
        self::assertSame(0, (int) $this->cell("SELECT COUNT(*) FROM audit_log WHERE action = 'property.listing.renew' AND subject_id = :id", ['id' => $id]));

        $this->connection->executeStatement('UPDATE listing_media SET listing_id = :id WHERE listing_id = :parking', ['parking' => $parking, 'id' => $id]);
        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$id.'/renew', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$id.'"] form[action$="/renew"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('submitted', $this->statusOf($id), 'avec photo : repart en moderation');
        self::assertNull($this->listingRow($id)['published_at']);
        self::assertSame(1, (int) $this->cell("SELECT COUNT(*) FROM audit_log WHERE action = 'property.listing.renew' AND subject_id = :id", ['id' => $id]));
    }

    public function testEveryOwnerActionRequiresItsCsrfToken(): void
    {
        $id = $this->published(self::ALICE);
        $this->actAs(self::ALICE);

        foreach (self::ALL as $action) {
            // Ni jeton, ni jeton d'une autre action, ni jeton d'une autre annonce.
            foreach ([['_token' => ''], ['_token' => $this->csrfToken('listing_archive_'.$id)], ['_token' => $this->csrfToken('listing_'.$action.'_'.Uuid::v7()->toRfc4122())], []] as $body) {
                $this->client->request('POST', '/fr/my-listings/'.$id.'/'.$action, $body);
                self::assertSame(403, $this->httpStatus(), $action);
                self::assertSame('published', $this->statusOf($id), $action);
            }
            // Jamais en GET.
            $this->client->request('GET', '/fr/my-listings/'.$id.'/'.$action);
            self::assertSame(405, $this->httpStatus(), $action);
        }
    }

    public function testPublicationAndExpiryDatesAreShown(): void
    {
        $id = $this->published(self::ALICE);
        $draft = $this->draftFor(self::ALICE, null, ['price' => 140_000_000]);
        $this->actAs(self::ALICE);

        $page = $this->get('/fr/my-listings');
        $row = $this->listingRow($id);
        $published = $page->filter('li[data-listing="'.$id.'"] [data-published-at] time');
        $expires = $page->filter('li[data-listing="'.$id.'"] [data-expires-at] time');
        self::assertSame(substr((string) $row['published_at'], 0, 10), $published->text());
        self::assertSame(substr((string) $row['expires_at'], 0, 10), $expires->text());
        self::assertCount(0, $page->filter('li[data-listing="'.$draft.'"] [data-dates]'), 'un brouillon n\'a pas de dates');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function published(string $ownerEmail, array $options = [], ?string $agencyId = null): string
    {
        $id = $this->draftFor($ownerEmail, $agencyId, $options + ['price' => 250_000_000]);
        $submitter = null === $agencyId ? $ownerEmail : self::A_MANAGER;
        $this->transition($id, ListingTransition::Submit, $submitter);
        $this->transition($id, ListingTransition::StartModeration, null);
        $this->transition($id, ListingTransition::Publish, self::MODERATOR);

        return $id;
    }

    /**
     * Actions du proprietaire proposees (boutons de la carte), dans l'ordre de la page.
     *
     * @return list<string>
     */
    private function offered(Crawler $item): array
    {
        return array_values(array_filter(
            $item->filter('button[data-action]')->each(static fn (Crawler $b): string => (string) $b->attr('data-action')),
            static fn (string $a): bool => \in_array($a, self::ALL, true),
        ));
    }
}
