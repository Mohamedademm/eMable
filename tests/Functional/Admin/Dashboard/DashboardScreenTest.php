<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Dashboard;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;

/**
 * L3-c : le tableau de bord affiche les chiffres agreges ; les indicateurs sans donnee ou des Lots 5+ sont marques
 * « non disponible » (data-available="0"), jamais 0. Corps de page verifies.
 */
final class DashboardScreenTest extends AdminWebTestCase
{
    public function testUnavailableAndEmptyKpisAreMarkedNotAvailableNeverZero(): void
    {
        $this->loginAs($this->createPlatformUser('dash.moderator@example.test', [RoleCatalog::ROLE_MODERATOR]));
        $crawler = $this->client->request('GET', '/fr/admin/dashboard');
        self::assertResponseIsSuccessful();

        foreach (['kpi-qualified-leads', 'kpi-visit-conversion', 'kpi-transaction-conversion'] as $id) {
            $cell = $crawler->filter('#'.$id);
            self::assertCount(1, $cell, $id);
            self::assertSame('0', $cell->attr('data-available'), $id);
            self::assertNull($cell->attr('data-value'), $id.' : aucune valeur numerique pour un indicateur des Lots 5+');
            self::assertDoesNotMatchRegularExpression('/\d/', $cell->text(), $id.' : jamais un chiffre (0 compris)');
        }
        // Sans decision de moderation ni annonce active : « pas de donnee », pas 0.
        foreach (['kpi-moderation-median', 'kpi-moderation-p90', 'kpi-publication-median', 'kpi-publication-p90', 'kpi-essentials'] as $id) {
            self::assertSame('0', $crawler->filter('#'.$id)->attr('data-available'), $id);
            self::assertNull($crawler->filter('#'.$id)->attr('data-value'), $id);
        }
        // Les comptes de decisions et d'annonces actives, eux, sont de vrais zeros.
        self::assertSame('1', $crawler->filter('#kpi-active-listings')->attr('data-available'));
        self::assertSame('0', $crawler->filter('#kpi-active-listings')->attr('data-value'));
        $this->assertNoInlineCode((string) $this->client->getResponse()->getContent(), 'tableau de bord');
    }

    public function testAccountFiguresOnThePageEqualAnIndependentCount(): void
    {
        $viewer = $this->createPlatformUser('dash.support@example.test', [RoleCatalog::ROLE_SUPPORT]);
        $this->createUser('dash.active1@example.test');
        $this->createUser('dash.active2@example.test');
        $this->createUser('dash.pending@example.test', false);
        $suspended = $this->createUser('dash.suspended@example.test');
        $suspended->suspend(new \DateTimeImmutable());
        $closed = $this->createUser('dash.closed@example.test');
        $closed->closeAndAnonymize(new \DateTimeImmutable());
        $this->em->flush();

        // Decompte independant : objets du domaine, calcul en PHP.
        $active = $pending = $suspendedCount = 0;
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if ($user->isClosed()) {
                continue;
            }
            match (true) {
                $user->isSuspended() => ++$suspendedCount,
                $user->isVerified() => ++$active,
                default => ++$pending,
            };
        }

        $this->loginAs($viewer);
        $crawler = $this->client->request('GET', '/fr/admin/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSame((string) $active, $crawler->filter('#kpi-active-accounts')->attr('data-value'));
        self::assertSame((string) $pending, $crawler->filter('#kpi-pending-accounts')->attr('data-value'));
        self::assertSame((string) $suspendedCount, $crawler->filter('#kpi-suspended-accounts')->attr('data-value'));
        self::assertSame(1, $suspendedCount);
        self::assertGreaterThanOrEqual(3, $active);
        // Un tableau d'indicateurs agreges : aucune adresse ni nom de compte dans la page.
        self::assertStringNotContainsString('dash.active1@example.test', (string) $this->client->getResponse()->getContent());
    }

    public function testOrdinaryUsersAndAnonymousCannotSeeTheDashboard(): void
    {
        $this->client->request('GET', '/fr/admin/dashboard');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->loginAs($this->createUser('dash.plain@example.test'));
        $this->client->request('GET', '/fr/admin/dashboard');
        self::assertResponseStatusCodeSame(403);
    }
}
