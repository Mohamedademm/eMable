<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Property\Domain\Operation;

final class SimilarListingsTest extends SearchDatabaseTestCase
{
    public function testSimilarListingsNeverIncludeTheCurrentOneOrNonPublished(): void
    {
        $current = $this->fixtures->listing(['title' => 'Courante', 'price' => 250_000_000, 'area' => 100]);
        $close = $this->fixtures->listing(['title' => 'Proche', 'price' => 260_000_000, 'area' => 95]);
        $far = $this->fixtures->listing(['title' => 'Trop chere', 'price' => 900_000_000]);
        $otherCity = $this->fixtures->listing(['title' => 'Autre ville', 'city' => 'sfax-ville', 'price' => 250_000_000]);
        $otherOperation = $this->fixtures->listing(['title' => 'Location', 'operation' => Operation::Rent, 'price' => 900_000]);
        $villa = $this->fixtures->listing(['title' => 'Villa', 'type' => 'villa', 'price' => 255_000_000]);
        $hidden = [];
        foreach (['draft', 'submitted', 'in_moderation', 'rejected', 'suspended', 'reserved', 'sold', 'expired', 'archived', 'deleted', 'cancelled'] as $status) {
            $hidden[$status] = $this->fixtures->listing(['title' => 'Cache '.$status, 'status' => $status, 'price' => 250_000_000]);
        }
        $expired = $this->fixtures->listing(['title' => 'Expiree non traitee', 'status' => 'published', 'expiresInDays' => -3, 'publishedDaysAgo' => 9, 'price' => 250_000_000]);

        $similar = array_map(static fn ($c) => $c->reference, $this->similar->forReference($current->getReference(), 'fr'));

        self::assertNotContains($current->getReference(), $similar);
        self::assertContains($close->getReference(), $similar);
        self::assertSame($close->getReference(), $similar[0], 'Same type, closest price first');
        self::assertContains($villa->getReference(), $similar, 'Same category, other type');
        foreach ([$far, $otherCity, $otherOperation, $expired, ...array_values($hidden)] as $excluded) {
            self::assertNotContains($excluded->getReference(), $similar, $excluded->getReference());
        }
    }

    public function testASoldListingStillGetsSimilarOnesButAHiddenOneGetsNone(): void
    {
        $this->fixtures->listing(['title' => 'Candidate']);
        $sold = $this->fixtures->listing(['title' => 'Vendue', 'status' => 'sold']);
        $draft = $this->fixtures->listing(['title' => 'Brouillon', 'status' => 'draft']);

        self::assertCount(1, $this->similar->forReference($sold->getReference(), 'fr'));
        self::assertSame([], $this->similar->forReference($draft->getReference(), 'fr'));
        self::assertSame([], $this->similar->forReference('EM-2026-999999', 'fr'));
    }

    public function testTheListIsBoundedToSix(): void
    {
        $current = $this->fixtures->listing(['title' => 'Courante']);
        for ($i = 0; $i < 10; ++$i) {
            $this->fixtures->listing(['title' => 'Voisine '.$i]);
        }

        self::assertCount(6, $this->similar->forReference($current->getReference(), 'fr'));
        self::assertCount(3, $this->similar->forReference($current->getReference(), 'fr', 3));
    }
}
