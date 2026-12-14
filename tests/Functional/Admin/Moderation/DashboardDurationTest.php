<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

use App\Tests\Functional\Admin\Support\TestLabels;

/**
 * Tableau de bord : les delais KPI sont affiches en duree lisible (« 1 h 5 min »), pas en minutes decimales ; la valeur
 * brute (secondes) reste dans data-value pour les outils.
 */
final class DashboardDurationTest extends ModerationWebTestCase
{
    use TestLabels;

    public function testModerationDelaysAreShownAsHoursAndMinutes(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->publishAs($this->moderatorB, $id);
        // Soumission 1 h 05 min (3 900 s) avant la decision.
        $this->connection->executeStatement(
            "UPDATE listing_status_history SET occurred_at = (SELECT occurred_at FROM listing_status_history WHERE listing_id = :id AND transition = 'publish') - interval '3900 seconds' WHERE listing_id = :id AND transition = 'submit'",
            ['id' => $id],
        );
        $this->addTestLabels(['admin.duration.hours_minutes' => 'DUR {hours}h{minutes}']);
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/dashboard');

        self::assertResponseIsSuccessful();
        $median = $crawler->filter('#kpi-moderation-median');
        self::assertSame('1', $median->attr('data-available'));
        self::assertSame('3900', (string) (int) $median->attr('data-value'));
        self::assertSame('DUR 1h5', trim($median->text()));
        self::assertSame('DUR 1h5', trim($crawler->filter('#kpi-publication-p90')->text()));
        self::assertStringNotContainsString('65', trim($median->text()), 'plus de minutes brutes');
    }
}
