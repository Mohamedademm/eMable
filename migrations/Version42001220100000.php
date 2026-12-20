<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 4.B (plage 4200-4299, L4-j) : profil PUBLIC d'agence, OPT-IN.
 *
 * `public_profile_enabled` vaut FAUX par defaut : aucune agence existante n'est publiee par cette migration ; seule l'activation
 * par un administrateur d'agence (proprietaire) cree une page publique. Description, zones desservies et logo n'ont de sens
 * (et ne sont lus par le public) que si le profil est active ; la base impose en plus qu'un logo ait un type de fichier.
 *
 * Colonnes ajoutees avec une valeur constante ou NULL : pas de reecriture de table ni de verrou long. Idempotente (IF NOT EXISTS),
 * reversible (down() retire les colonnes ; le fichier du logo reste dans le stockage des medias, hors base).
 */
final class Version42001220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 4.B : organization.public_profile_enabled, public_description, public_areas, logo_key, logo_mime_type (profil public opt-in)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization ADD COLUMN IF NOT EXISTS public_profile_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE organization ADD COLUMN IF NOT EXISTS public_description TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE organization ADD COLUMN IF NOT EXISTS public_areas VARCHAR(300) DEFAULT NULL');
        $this->addSql('ALTER TABLE organization ADD COLUMN IF NOT EXISTS logo_key VARCHAR(60) DEFAULT NULL');
        $this->addSql('ALTER TABLE organization ADD COLUMN IF NOT EXISTS logo_mime_type VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE organization DROP CONSTRAINT IF EXISTS organization_logo_coherent');
        $this->addSql('ALTER TABLE organization ADD CONSTRAINT organization_logo_coherent CHECK ((logo_key IS NULL) = (logo_mime_type IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization DROP CONSTRAINT IF EXISTS organization_logo_coherent');
        foreach (['logo_mime_type', 'logo_key', 'public_areas', 'public_description', 'public_profile_enabled'] as $column) {
            $this->addSql(\sprintf('ALTER TABLE organization DROP COLUMN IF EXISTS %s', $column));
        }
    }
}
