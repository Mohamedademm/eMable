<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 4.0 (L4, ecrans admin des referentiels) : drapeau `active` des gouvernorats, villes et quartiers (les types de
 * biens et les equipements l'ont deja). Desactiver un referentiel le retire des formulaires et filtres des NOUVELLES
 * annonces ; il n'efface rien et les annonces existantes restent affichees.
 *
 * Valeur par defaut TRUE : toutes les lignes existantes (et celles que l'import des delegations insere sans citer la
 * colonne) restent actives. L'import ne reecrit jamais ce drapeau (ON CONFLICT ... DO UPDATE ne touche que les noms).
 * Idempotente (IF NOT EXISTS / IF EXISTS), colonne a valeur constante : pas de reecriture de table ni de verrou long.
 * Plage de migrations reservee a la tache 4.0 : 4000-4099.
 */
final class Version40001220100000 extends AbstractMigration
{
    private const TABLES = ['region', 'city', 'district'];

    public function getDescription(): string
    {
        return 'Lot 4.0 : region.active, city.active, district.active (referentiels desactivables)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ADD COLUMN IF NOT EXISTS active BOOLEAN DEFAULT true NOT NULL', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP COLUMN IF EXISTS active', $table));
        }
    }
}
