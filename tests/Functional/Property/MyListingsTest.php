<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Property\Domain\ListingTransition;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Mes annonces" : contenu de la liste, espaces (moi / agences), filtre par statut, actions PERMISES a chaque role,
 * archiver / restaurer / annuler un brouillon avec jeton CSRF.
 */
final class MyListingsTest extends PropertyWebTestCase
{
    public function testEachUserSeesOnlyTheirOwnListingsWithTheirContent(): void
    {
        $alice = $this->draftFor(self::ALICE, null, ['title' => 'Villa de Alice avec jardin']);
        $bob = $this->draftFor(self::BOB, null, ['title' => 'Studio de Bob pres du centre']);
        $agency = $this->draftFor(self::A_AGENT, $this->agencyA, ['title' => 'Bureau de l’agence A au Lac']);

        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings');
        self::assertSame([$alice], $this->listedIds($page));
        $item = $page->filter('li[data-listing="'.$alice.'"]');
        self::assertStringContainsString('Villa de Alice avec jardin', $item->text());
        self::assertStringContainsString((string) $this->listingRow($alice)['reference'], $item->text());
        self::assertStringContainsString('À vendre', $item->text());
        self::assertStringContainsString('Appartement', $item->text());
        self::assertStringContainsString('Tunis', $item->text());
        self::assertStringContainsString('TND', $item->text());
        self::assertSame($this->trans('listing.status.draft'), trim($item->filter('.badge')->first()->text()));
        self::assertCount(1, $item->filter('img[src^="/media/"]'), 'photo principale en miniature');
        self::assertStringNotContainsString('Studio de Bob', $this->body());
        self::assertStringNotContainsString('Bureau de l’agence A', $this->body());

        $this->actAs(self::BOB);
        self::assertSame([$bob], $this->listedIds($this->get('/fr/my-listings')));

        // Agence A : l'agent, le manager et l'assistant voient les annonces de l'agence ; l'agence B n'en voit aucune.
        foreach ([self::A_AGENT, self::A_MANAGER, self::A_OWNER, self::A_ASSISTANT] as $email) {
            $this->actAs($email);
            self::assertSame([$agency], $this->listedIds($this->get('/fr/my-listings')), $email);
        }
        $this->actAs(self::B_MANAGER);
        $page = $this->get('/fr/my-listings');
        self::assertSame([], $this->listedIds($page));
        self::assertCount(1, $page->filter('#my-listings-empty'));
        self::assertStringContainsString($this->trans('property.my.empty'), $this->pageText());
    }

    public function testTheSpaceSelectorSeparatesPersonalAndAgencyListings(): void
    {
        $mine = $this->draftFor(self::A_MANAGER, null, ['title' => 'Mon appartement personnel au Lac']);
        $agency = $this->draftFor(self::A_MANAGER, $this->agencyA, ['title' => 'Bien de l’agence A au Lac', 'price' => 300_000_000]);
        $this->actAs(self::A_MANAGER);

        $page = $this->get('/fr/my-listings');
        self::assertEqualsCanonicalizing([$mine, $agency], $this->listedIds($page));
        $options = $page->filter('#scope option')->each(static fn (Crawler $o): string => (string) $o->attr('value'));
        self::assertSame(['all', 'me', $this->agencyA], $options);

        self::assertSame([$mine], $this->listedIds($this->get('/fr/my-listings?scope=me')));
        self::assertSame([$agency], $this->listedIds($this->get('/fr/my-listings?scope='.$this->agencyA)));

        // Une agence dont je ne suis pas membre est ignoree comme un espace inconnu : jamais ses annonces.
        $other = $this->draftFor(self::B_MANAGER, $this->agencyB);
        $page = $this->get('/fr/my-listings?scope='.$this->agencyB);
        self::assertEqualsCanonicalizing([$mine, $agency], $this->listedIds($page));
        self::assertNotContains($other, $this->listedIds($page));
        $page = $this->get('/fr/my-listings?scope=n-importe-quoi&status=pas-un-statut');
        self::assertSame(200, $this->httpStatus());
        self::assertEqualsCanonicalizing([$mine, $agency], $this->listedIds($page));
    }

    public function testTheStatusFilterAndItsCounts(): void
    {
        $draft = $this->draftFor(self::ALICE, null, ['price' => 100_000_000]);
        $submitted = $this->draftFor(self::ALICE, null, ['price' => 110_000_000]);
        $published = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $this->transition($submitted, ListingTransition::Submit, self::ALICE);
        $this->transition($published, ListingTransition::Submit, self::ALICE);
        $this->transition($published, ListingTransition::StartModeration, null);
        $this->transition($published, ListingTransition::Publish, self::MODERATOR);

        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings');
        self::assertCount(3, $this->listedIds($page));
        self::assertStringContainsString('(3)', $page->filter('#status-filter')->text());
        self::assertSame(
            ['draft', 'submitted', 'published'],
            array_values(array_intersect(['draft', 'submitted', 'published'], $page->filter('[data-status-filter]')->each(static fn (Crawler $a): string => (string) $a->attr('data-status-filter')))),
        );

        self::assertSame([$draft], $this->listedIds($this->get('/fr/my-listings?status=draft')));
        self::assertSame([$submitted], $this->listedIds($this->get('/fr/my-listings?status=submitted')));
        self::assertSame([$published], $this->listedIds($this->get('/fr/my-listings?status=published')));
        $page = $this->get('/fr/my-listings?status=archived');
        self::assertSame([], $this->listedIds($page));
        self::assertStringContainsString($this->trans('property.my.empty_filtered'), $this->pageText());
        self::assertSame('true', $this->get('/fr/my-listings?status=published')->filter('[data-status-filter="published"]')->attr('aria-current'));
    }

    public function testThePageIsPaginated(): void
    {
        $ids = [];
        for ($i = 0; $i < 22; ++$i) {
            $ids[] = $this->draftFor(self::ALICE, null, ['photo' => false, 'price' => 100_000_000 + $i * 1_000_000]);
        }
        $this->actAs(self::ALICE);
        $first = $this->listedIds($this->get('/fr/my-listings'));
        self::assertCount(20, $first);
        self::assertCount(1, $this->client->getCrawler()->filter('#pagination a[rel="next"]'));
        $second = $this->listedIds($this->get('/fr/my-listings?page=2'));
        self::assertCount(2, $second);
        self::assertSame([], array_intersect($first, $second));
        self::assertEqualsCanonicalizing($ids, array_merge($first, $second));
        self::assertCount(2, $this->listedIds($this->get('/fr/my-listings?page=99')), 'une page hors bornes retombe sur la derniere');
    }

    public function testActionsOfferedDependOnTheRoleAndTheStatus(): void
    {
        $draft = $this->draftFor(self::A_AGENT, $this->agencyA, ['price' => 200_000_000]);

        // Agent : modifier et dupliquer, mais ni soumettre, ni annuler le brouillon, ni archiver (listing.publish / listing.delete = manager).
        $this->actAs(self::A_AGENT);
        $item = $this->get('/fr/my-listings')->filter('li[data-listing="'.$draft.'"]');
        self::assertCount(1, $item->filter('a[href$="/edit/details"]'));
        self::assertCount(1, $item->filter('button[data-action="duplicate"]'));
        self::assertCount(0, $item->filter('a[data-action="submit"]'));
        self::assertCount(0, $item->filter('button[data-action="delete"]'));

        // Assistant : lecture seule (apercu seulement).
        $this->actAs(self::A_ASSISTANT);
        $item = $this->get('/fr/my-listings')->filter('li[data-listing="'.$draft.'"]');
        self::assertCount(1, $item->filter('a[href$="/preview"]'));
        self::assertCount(0, $item->filter('a[href*="/edit/"]'));
        self::assertCount(0, $item->filter('button'));
        self::assertCount(0, $item->filter('a[data-action="submit"]'));

        // Manager : tout pour un brouillon.
        $this->actAs(self::A_MANAGER);
        $item = $this->get('/fr/my-listings')->filter('li[data-listing="'.$draft.'"]');
        self::assertCount(1, $item->filter('a[data-action="submit"]'));
        self::assertCount(1, $item->filter('button[data-action="delete"]'));
        self::assertCount(1, $item->filter('button[data-action="duplicate"]'));
        self::assertCount(0, $item->filter('button[data-action="archive"]'), 'un brouillon s\'annule, il ne s\'archive pas');
    }

    public function testCancelADraftArchiveAndRestoreWithCsrf(): void
    {
        $draft = $this->draftFor(self::ALICE, null, ['price' => 100_000_000]);
        $live = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $this->transition($live, ListingTransition::Submit, self::ALICE);
        $this->transition($live, ListingTransition::StartModeration, null);
        $this->transition($live, ListingTransition::Publish, self::MODERATOR);
        $this->actAs(self::ALICE);

        // Sans jeton, ou avec un jeton d'une autre action : refus, rien ne change.
        $this->client->request('POST', '/fr/my-listings/'.$draft.'/delete');
        self::assertSame(403, $this->httpStatus());
        $this->client->request('POST', '/fr/my-listings/'.$draft.'/delete', ['_token' => $this->csrfToken('listing_archive_'.$draft)]);
        self::assertSame(403, $this->httpStatus());
        self::assertSame('draft', $this->statusOf($draft));
        // Un lien (GET) ne peut jamais declencher l'action.
        $this->get('/fr/my-listings/'.$draft.'/delete');
        self::assertSame(405, $this->httpStatus());

        // Annuler le brouillon : disparait de la liste, statut "deleted", historique et audit.
        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$draft.'/delete', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$draft.'"] form[action$="/delete"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        $page = $this->followAll();
        self::assertStringContainsString($this->trans('property.my.done.delete'), $this->flashText($page));
        self::assertSame('deleted', $this->statusOf($draft));
        self::assertSame([$live], $this->listedIds($page));
        self::assertSame(1, $this->auditCount('property.listing.delete', $this->user(self::ALICE)->getId()->toRfc4122()));
        $this->get('/fr/my-listings/'.$draft.'/preview');
        self::assertSame(404, $this->httpStatus(), 'une annonce supprimee n\'existe plus pour son auteur');

        // Archiver une annonce publiee, puis la restaurer en brouillon.
        $page = $this->get('/fr/my-listings');
        $this->client->request('POST', '/fr/my-listings/'.$live.'/archive', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$live.'"] form[action$="/archive"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('archived', $this->statusOf($live));
        $page = $this->get('/fr/my-listings?status=archived');
        self::assertSame([$live], $this->listedIds($page));
        self::assertCount(1, $page->filter('button[data-action="restore"]'));
        $this->client->request('POST', '/fr/my-listings/'.$live.'/restore', ['_token' => $this->tokenIn($page, 'li[data-listing="'.$live.'"] form[action$="/restore"]')]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertSame('draft', $this->statusOf($live));
        self::assertSame(['draft', 'submitted', 'in_moderation', 'published', 'archived', 'draft'], array_map('strval', $this->connection->fetchFirstColumn('SELECT to_status FROM listing_status_history WHERE listing_id = :l ORDER BY occurred_at ASC, id ASC', ['l' => $live])));

        // Une action interdite par le cycle de vie (annuler une annonce deja publiee) est refusee avec un message, sans changement.
        $this->transition($live, ListingTransition::Submit, self::ALICE);
        $this->transition($live, ListingTransition::StartModeration, null);
        $this->transition($live, ListingTransition::Publish, self::MODERATOR);
        $this->client->request('POST', '/fr/my-listings/'.$live.'/delete', ['_token' => $this->csrfToken('listing_delete_'.$live)]);
        self::assertResponseRedirects('/fr/my-listings');
        self::assertStringContainsString($this->trans('property.listing.transition_forbidden'), $this->flashText($this->followAll()));
        self::assertSame('published', $this->statusOf($live));
    }

    public function testTheNumberOfSqlQueriesDoesNotGrowWithTheNumberOfListings(): void
    {
        // Quatre sortes d'annonces (personnelle/agence x brouillon/correction demandee) : le nombre de decisions du Voter
        // depend de ce melange, pas du nombre d'annonces. On le garde identique dans les deux mesures.
        $create = function (int $i): void {
            $id = $this->draftFor(self::A_MANAGER, 0 === $i % 2 ? $this->agencyA : null, ['price' => 100_000_000 + $i * 1_000_000]);
            if ($i % 4 >= 2) {
                $this->transition($id, ListingTransition::Submit, self::A_MANAGER);
                $this->transition($id, ListingTransition::StartModeration, null);
                $this->transition($id, ListingTransition::RequestCorrection, self::MODERATOR, 'Ajoutez des photos.');
            }
        };
        for ($i = 0; $i < 4; ++$i) {
            $create($i);
        }
        $this->actAs(self::A_MANAGER);
        $this->get('/fr/my-listings'); // echauffe les caches du noyau (metadonnees, traductions)
        $few = $this->queriesOf('/fr/my-listings');

        for ($i = 4; $i < 16; ++$i) {
            $create($i);
        }
        $page = $this->get('/fr/my-listings');
        self::assertCount(16, $this->listedIds($page));
        self::assertGreaterThan(0, $page->filter('[data-reason]')->count(), 'les motifs sont affiches');
        $many = $this->queriesOf('/fr/my-listings');

        self::assertSame($few, $many, 'meme nombre de requetes pour 4 et pour 16 annonces (jointures et requetes groupees, pas de N+1)');
        self::assertLessThanOrEqual(30, $many);
    }

    public function testDestructiveActionsAskForConfirmationWithATranslatedMessage(): void
    {
        $draft = $this->draftFor(self::ALICE, null, ['price' => 100_000_000]);
        $live = $this->draftFor(self::ALICE, null, ['price' => 120_000_000]);
        $this->transition($live, ListingTransition::Submit, self::ALICE);
        $this->transition($live, ListingTransition::StartModeration, null);
        $this->transition($live, ListingTransition::Publish, self::MODERATOR);
        $this->actAs(self::ALICE);
        $page = $this->get('/fr/my-listings');

        foreach ([[$draft, 'delete'], [$live, 'archive']] as [$id, $action]) {
            $form = $page->filter('li[data-listing="'.$id.'"] form[action$="/'.$action.'"]');
            self::assertCount(1, $form, $action);
            self::assertSame(['confirm', 'submit-guard'], preg_split('/\s+/', (string) $form->attr('data-controller')), 'le controleur de confirmation passe AVANT la garde d\'envoi');
            $reference = (string) $this->listingRow($id)['reference'];
            self::assertSame($this->trans('property.my.confirm.'.$action, ['reference' => $reference]), $form->attr('data-confirm-message-value'));
            self::assertNotSame('', trim((string) $form->attr('data-confirm-message-value')));
        }

        // Dupliquer et restaurer ne sont pas destructifs : pas de confirmation.
        self::assertNull($page->filter('li[data-listing="'.$draft.'"] form[action$="/duplicate"]')->attr('data-confirm-message-value'));
        self::assertStringNotContainsString('onsubmit', $this->body(), 'CSP : aucun gestionnaire inline');
    }

    public function testConfirmationMessagesExistInEveryLanguage(): void
    {
        foreach (['fr', 'en', 'ar'] as $locale) {
            foreach (['delete', 'archive'] as $action) {
                $key = 'property.my.confirm.'.$action;
                $text = $this->trans($key, [], 'messages', $locale);
                self::assertNotSame($key, $text, $locale.' : message de confirmation manquant');
            }
        }
    }

    /**
     * Nombre de requetes SQL de la page (profileur Symfony, collecteur "db").
     */
    private function queriesOf(string $path): int
    {
        $this->client->enableProfiler();
        $this->get($path);
        self::assertSame(200, $this->httpStatus());
        $profile = $this->client->getProfile();
        self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile, 'profileur actif en test');
        /** @var \Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector $db */
        $db = $profile->getCollector('db');

        return $db->getQueryCount();
    }

    /**
     * @return list<string> identifiants des annonces affichees, dans l'ordre de la page
     */
    private function listedIds(Crawler $page): array
    {
        return $page->filter('#my-listings > li')->each(static fn (Crawler $li): string => (string) $li->attr('data-listing'));
    }
}
