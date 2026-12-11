<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\DataFixtures\DemoIdentityFixtures;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Fixtures de demo (README, section Demo) : chargees dans la transaction du test (base de TEST,
 * annulee a la fin), jamais sur la base de developpement ni de production.
 */
final class DemoFixturesTest extends IdentityWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $container = static::getContainer();
        (new DemoIdentityFixtures($container->get(UserPasswordHasherInterface::class), $container->get(ClockInterface::class)))->load($this->em);
        $this->em->clear();
    }

    public function testDemoDataHasTwoAgenciesAndOnlyReservedAddresses(): void
    {
        self::assertSame(2, $this->countRows("SELECT COUNT(*) FROM organization WHERE slug IN ('demo-alpha', 'demo-beta')"));
        self::assertSame(\count(DemoIdentityFixtures::ACCOUNTS), $this->countRows("SELECT COUNT(*) FROM app_user WHERE email LIKE '%@example.test'"));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM app_user WHERE email NOT LIKE '%@example.test'"));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM membership m JOIN organization o ON o.id = m.organization_id WHERE o.slug = 'demo-beta' AND m.role = 'owner'",
        ));
    }

    public function testDemoOwnerCanSignInAndSeesOnlyTheirAgency(): void
    {
        $this->login('owner.alpha@example.test', DemoIdentityFixtures::DEMO_PASSWORD);
        self::assertSame('/fr/account', $this->currentPath());

        $crawler = $this->client->request('GET', '/fr/organizations');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Agence Alpha (demo)', $html);
        self::assertStringNotContainsString('Agence Beta (demo)', $html);
        self::assertCount(1, $crawler->filter('[data-organization]'));
    }

    public function testDemoAdminMustEnrollMfaFirst(): void
    {
        $this->login('admin@example.test', DemoIdentityFixtures::DEMO_PASSWORD);
        self::assertSame('/fr/account/security', $this->currentPath());

        $this->client->request('GET', '/admin/_probe');
        self::assertResponseStatusCodeSame(303);
        self::assertSelectorNotExists('#admin-probe');
    }
}
