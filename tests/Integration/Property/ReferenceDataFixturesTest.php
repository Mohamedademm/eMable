<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\DataFixtures\DemoIdentityFixtures;
use App\DataFixtures\ReferenceDataFixtures;
use App\Property\Infrastructure\ReferenceData\ReferenceData;
use App\Property\Infrastructure\ReferenceData\ReferenceDataLoader;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * "doctrine:fixtures:load --purge-exclusions=audit_log" vide TOUTES les tables mappees, referentiels compris :
 * apres le chargement, l'assistant d'annonce doit pourtant trouver ses types, equipements et gouvernorats.
 * Meme procedure que la commande (purge puis fixtures), dans la transaction annulee du test.
 */
final class ReferenceDataFixturesTest extends DatabaseTestCase
{
    public function testLoadingTheFixturesWithThePurgeLeavesTheReferenceDataInPlace(): void
    {
        $container = self::getContainer();
        $purger = new ORMPurger($this->em, ['audit_log']);
        $executor = new ORMExecutor($this->em, $purger);
        $executor->execute([
            new ReferenceDataFixtures($container->get(ReferenceDataLoader::class)),
            new DemoIdentityFixtures($container->get(UserPasswordHasherInterface::class), $container->get(ClockInterface::class)),
        ]);

        $count = fn (string $table): int => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table);
        self::assertSame(\count(ReferenceData::REGIONS), $count('region'), 'governorates are back after the purge');
        self::assertSame(\count(ReferenceData::CITIES), $count('city'));
        self::assertSame(\count(ReferenceData::DISTRICTS), $count('district'));
        self::assertSame(\count(ReferenceData::PROPERTY_TYPES), $count('property_type'), 'the wizard needs its property types');
        self::assertSame(\count(ReferenceData::AMENITIES), $count('amenity'));
        self::assertSame(1, $count('country'));
        self::assertSame(\count(DemoIdentityFixtures::ACCOUNTS), $count('app_user'), 'the demo accounts are loaded too');
    }
}
