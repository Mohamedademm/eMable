<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Property\Domain\ListingStatus;
use App\Search\Domain\PublicStatus;
use App\Search\Domain\SearchCriteria;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Le public ne voit QUE les annonces publiees et non expirees (L4-a/L4-b), a la recherche, au comptage, a la suggestion, aux
 * similaires et a la fiche, sans que la commande d'expiration ait tourne.
 */
final class PublicVisibilityTest extends SearchDatabaseTestCase
{
    public function testExpiredButStillPublishedListingIsNeverReturned(): void
    {
        $visible = $this->fixtures->listing(['title' => 'Annonce encore valable', 'expiresInDays' => 5]);
        // Statut encore "published" mais fin de publication depassee : la commande d'expiration n'a pas tourne.
        $expired = $this->fixtures->listing(['title' => 'Annonce perimee', 'expiresInDays' => -1, 'publishedDaysAgo' => 10]);
        // Fin de publication absente : jamais disponible.
        $noEnd = $this->fixtures->listing(['title' => 'Annonce sans fin', 'expiresInDays' => null]);

        $references = $this->references();

        self::assertContains($visible->getReference(), $references);
        self::assertNotContains($expired->getReference(), $references);
        self::assertNotContains($noEnd->getReference(), $references);
        self::assertSame(1, $this->search->search($this->criteria(), 'fr')->total);
        self::assertNotNull($this->query->findByReference($visible->getReference(), 'fr'));
        self::assertNull($this->query->findByReference($expired->getReference(), 'fr'));
        self::assertSame(PublicStatus::Gone, $this->query->visibility($expired->getReference()));
        self::assertSame(PublicStatus::Gone, $this->query->visibility($noEnd->getReference()));
        self::assertNotContains($expired->getReference(), array_map(static fn ($c) => $c->reference, $this->query->latest('fr')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonAvailableStatuses(): iterable
    {
        foreach (ListingStatus::cases() as $status) {
            if (ListingStatus::Published !== $status) {
                yield $status->value => [$status->value];
            }
        }
    }

    /**
     * Un cas par statut : ni la recherche, ni le comptage, ni la suggestion, ni les similaires ne laissent paraitre une annonce non disponible.
     */
    #[DataProvider('nonAvailableStatuses')]
    public function testNonPublishedStatusesNeverAppearInSearchCountSuggestAndSimilar(string $status): void
    {
        // Seule annonce de "Sfax" et de "Lac 2" : si elle fuit, la ville/le quartier apparait dans les suggestions et les options.
        $hidden = $this->fixtures->listing(['status' => $status, 'city' => 'sfax-ville', 'title' => 'Villa secrete '.$status, 'type' => 'apartment']);
        $anchor = $this->fixtures->listing(['city' => 'sfax-ville', 'type' => 'apartment', 'title' => 'Appartement visible a Sfax']);

        $result = $this->search->search($this->criteria(['city' => 'sfax-ville']), 'fr');
        self::assertSame(1, $result->total, 'The count must ignore the '.$status.' listing.');
        self::assertSame([$anchor->getReference()], array_map(static fn ($c) => $c->reference, $result->items));

        // Recherche textuelle sur le titre du bien cache.
        self::assertSame([], $this->references(['q' => 'secrete']));
        // La reference exacte ne donne pas de fiche.
        if ('reserved' !== $status) {
            self::assertNull($this->query->findByReference($hidden->getReference(), 'fr'));
        }
        // Similaires de l'annonce visible : jamais l'annonce cachee.
        self::assertNotContains($hidden->getReference(), array_map(static fn ($c) => $c->reference, $this->similar->forReference($anchor->getReference(), 'fr')));
        // Suggestion : Sfax est suggere grace a l'annonce visible ; les villes n'ayant QUE des annonces non disponibles ne le sont pas.
        $only = $this->fixtures->listing(['status' => $status, 'city' => 'bizerte-ville', 'title' => 'Seule a Bizerte']);
        self::assertSame([], $this->search->suggest('Bizerte', 'fr'));
        self::assertNotContains('bizerte-ville', array_map(static fn ($o) => $o->code, $this->search->filterOptions(new SearchCriteria(), 'fr')->cities));
        self::assertSame(0, $this->cityStats->forCity('bizerte-ville', null, 'fr')?->publishedCount);
        unset($only);
    }

    public function testVisibilityMatchesThePhpRuleForEveryStatusAndExpiry(): void
    {
        $now = new \DateTimeImmutable();
        foreach (ListingStatus::cases() as $status) {
            foreach ([-3, 30] as $expiresIn) {
                $listing = $this->fixtures->listing(['status' => $status->value, 'expiresInDays' => $expiresIn, 'publishedDaysAgo' => 10, 'title' => 'Regle '.$status->value.' '.$expiresIn]);
                $hasStart = !\in_array($status->value, ['draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'deleted'], true);
                $expected = PublicStatus::of(
                    $status->value,
                    $hasStart ? $now->modify('-10 days') : null,
                    $hasStart ? $now->modify(\sprintf('%+d days', $expiresIn)) : null,
                    $now,
                );
                self::assertSame($expected, $this->query->visibility($listing->getReference()), \sprintf('status=%s expiresIn=%d', $status->value, $expiresIn));
                // La fiche (200) n'existe que pour Available/Reserved, et la recherche que pour Available.
                $view = $this->query->findByReference($listing->getReference(), 'fr');
                self::assertSame(\in_array($expected, [PublicStatus::Available, PublicStatus::Reserved], true), null !== $view, \sprintf('view status=%s expiresIn=%d', $status->value, $expiresIn));
                $inSearch = \in_array($listing->getReference(), $this->references(), true);
                self::assertSame(PublicStatus::Available === $expected, $inSearch, \sprintf('search status=%s expiresIn=%d', $status->value, $expiresIn));
            }
        }
    }

    public function testReservedIsViewableButNotSearchable(): void
    {
        $reserved = $this->fixtures->listing(['status' => 'reserved', 'title' => 'Bien reserve']);

        self::assertSame(PublicStatus::Reserved, $this->query->visibility($reserved->getReference()));
        self::assertSame(PublicStatus::Reserved, $this->query->findByReference($reserved->getReference(), 'fr')?->status);
        self::assertSame([], $this->references());
    }

    public function testSoldRentedExpiredAndArchivedAreGoneButNeverViewable(): void
    {
        foreach (['sold', 'rented', 'expired', 'archived'] as $status) {
            $listing = $this->fixtures->listing(['status' => $status, 'operation' => 'rented' === $status ? \App\Property\Domain\Operation::Rent : \App\Property\Domain\Operation::Sale, 'title' => 'Disparue '.$status]);
            self::assertSame(PublicStatus::Gone, $this->query->visibility($listing->getReference()), $status);
            self::assertNull($this->query->findByReference($listing->getReference(), 'fr'), $status);
        }
    }
}
