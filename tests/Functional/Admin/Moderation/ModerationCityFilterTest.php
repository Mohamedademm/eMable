<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

/**
 * L4 : le filtre « ville » de la file de moderation ne propose que les villes ACTIVES ; la file elle-meme et l'affichage
 * des annonces existantes ne changent pas.
 */
final class ModerationCityFilterTest extends ModerationWebTestCase
{
    public function testADeactivatedCityDisappearsFromTheFilterButItsListingsStayInTheQueue(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/moderation');
        self::assertResponseIsSuccessful();
        $codes = $crawler->filter('#moderation-city option')->each(static fn ($o): string => (string) $o->attr('value'));
        self::assertContains('tunis-ville', $codes);
        self::assertContains('hammamet', $codes);

        $this->em->getConnection()->executeStatement("UPDATE city SET active = false WHERE code = 'hammamet'");
        $this->em->clear();
        $crawler = $this->client->request('GET', '/fr/admin/moderation');
        $codes = $crawler->filter('#moderation-city option')->each(static fn ($o): string => (string) $o->attr('value'));
        self::assertNotContains('hammamet', $codes);
        self::assertContains('tunis-ville', $codes);

        // Une annonce situee dans une ville desactivee reste dans la file et affiche toujours sa ville.
        $this->em->getConnection()->executeStatement("UPDATE city SET active = false WHERE code = 'tunis-ville'");
        $this->em->clear();
        $crawler = $this->client->request('GET', '/fr/admin/moderation');
        self::assertResponseIsSuccessful();
        self::assertNotContains('tunis-ville', $crawler->filter('#moderation-city option')->each(static fn ($o): string => (string) $o->attr('value')));
        self::assertStringContainsString($id, $this->body(), 'l\'annonce reste dans la file');
        self::assertStringContainsString('Tunis', $crawler->filter('table')->text(), 'la ville de l\'annonce reste affichee');
    }
}
