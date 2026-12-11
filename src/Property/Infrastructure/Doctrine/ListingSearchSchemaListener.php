<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Doctrine;

use App\Property\Domain\Listing;
use App\Property\Infrastructure\Doctrine\Type\TsVectorType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Declare au schema Doctrine la colonne `listing.search_vector` (tsvector) et son index, SANS la mapper dans l'entite :
 * la colonne est entierement maintenue par un trigger PostgreSQL (migration Lot 2) et ne doit pas etre chargee
 * a chaque lecture d'annonce. Sans cette declaration, doctrine:schema:validate la signalerait comme "a supprimer".
 *
 * L'index est un GIN cree dans la migration ; Doctrine ne decrit pas la methode d'index, seulement son nom et ses colonnes.
 * Colonne preparee pour la recherche plein texte du Lot 4.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class ListingSearchSchemaListener
{
    public const COLUMN = 'search_vector';
    public const INDEX = 'idx_listing_search_vector';

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        if (Listing::class !== $event->getClassMetadata()->getName()) {
            return;
        }

        $table = $event->getClassTable();
        $table->addColumn(self::COLUMN, TsVectorType::NAME, ['notnull' => false]);
        $table->addIndex([self::COLUMN], self::INDEX);
    }
}
