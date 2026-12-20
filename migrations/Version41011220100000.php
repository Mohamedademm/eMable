<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 4.A (plage 4100-4199) : index de la page de catalogue par defaut (annonces publiees, plus recentes d'abord).
 *
 * Justification (EXPLAIN ANALYZE sur 100 000 annonces synthetiques, tests/Performance/Search) : sans cet index, le tri
 * `published_at DESC, id DESC LIMIT 12` parcourt toute la table en parallele (Q1 27 ms, Q2 23 ms, Q7 37 ms) ; avec lui il lit
 * les 12 premieres lignes de l'index (Q1 0,3 ms, Q2 0,2 ms, Q7 8 ms). La fraction expiree est filtree sur l'index sans le casser.
 *
 * Index partiel sur le seul statut 'published' (meme esprit que idx_listing_published_price) ; CREATE INDEX CONCURRENTLY : pas de
 * verrou d'ecriture sur `listing` en production, donc migration non transactionnelle. IF NOT EXISTS : rejouable.
 */
final class Version41011220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 4.A : index partiel idx_listing_published_recent (catalogue public, plus recentes d\'abord)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_listing_published_recent ON listing (published_at DESC, id DESC) WHERE ((status)::text = 'published'::text)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_listing_published_recent');
    }
}
