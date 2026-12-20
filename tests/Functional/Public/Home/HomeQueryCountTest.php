<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\Home;

use App\Tests\Functional\Search\SearchWebTestCase;

/** Accueil : nombre de requetes SQL borne et independant du volume (L4-o). Noyau en debug : seul le mode debug journalise les requetes. */
final class HomeQueryCountTest extends SearchWebTestCase
{
    public function testHomeUsesAFewQueriesWhateverTheDataSize(): void
    {
        $this->fixtures->listing(['photos' => 1]);
        $one = $this->sqlCountOf(fn () => $this->get('/fr'));
        for ($i = 0; $i < 12; ++$i) {
            $this->fixtures->listing(['photos' => 2, 'district' => 'tunis-lac-1']);
        }
        $this->client->getContainer()->get('cache.app')->clear();
        $many = $this->sqlCountOf(fn () => $this->get('/fr'));

        self::assertSelectorCount(8, '#home-latest article[data-card="public-listing"]');
        self::assertGreaterThanOrEqual(2, $many, 'the query journal is active (debug kernel)');
        self::assertLessThanOrEqual(6, $many);
        self::assertLessThanOrEqual($one + 1, $many, 'one query for the cards whatever their number');
    }
}
