<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Property\Infrastructure\ReferenceData\ReferenceDataLoader;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * Referentiels (types de bien, equipements, geographie) : la purge de doctrine:fixtures:load les vide comme le
 * reste, alors que l'assistant d'annonce en depend. On les recharge donc a chaque chargement des fixtures, avec le
 * MEME chargeur idempotent que la migration (identifiants deterministes, aucun doublon).
 */
final class ReferenceDataFixtures extends Fixture
{
    public function __construct(private readonly ReferenceDataLoader $loader)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $this->loader->load();
    }
}
