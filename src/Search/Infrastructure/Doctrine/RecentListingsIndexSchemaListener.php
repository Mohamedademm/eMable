<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Doctrine;

use App\Property\Domain\Listing;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Declare au schema Doctrine l'index partiel du catalogue public (migration Version41011220100000), SANS toucher a l'entite
 * Listing (module Property) : sans cette declaration, doctrine:schema:validate le signalerait comme "a supprimer".
 * Le sens de tri (DESC) n'est pas decrit par Doctrine ; seuls le nom, les colonnes et le predicat partiel sont compares.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class RecentListingsIndexSchemaListener
{
    public const INDEX = 'idx_listing_published_recent';

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        if (Listing::class !== $event->getClassMetadata()->getName()) {
            return;
        }

        $event->getClassTable()->addIndex(['published_at', 'id'], self::INDEX, [], ['where' => Listing::PUBLISHED_PREDICATE]);
    }
}
