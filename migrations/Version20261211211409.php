<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 2.B : photos des annonces (listing_media). Schema genere par doctrine:migrations:diff, complete a la main :
 * CHECK (type, taille, dimensions, position), trigger "20 photos au plus par annonce".
 * Les valeurs (8 Mo, 10 000 px, 20 photos) sont celles de App\Property\Media\Domain\MediaPolicy.
 */
final class Version20261211211409 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 2.B : listing_media (photos), contraintes et limite de 20 photos par annonce';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listing_media (id UUID NOT NULL, is_primary BOOLEAN NOT NULL, caption VARCHAR(200) DEFAULT NULL, thumbnails_ready_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, file_key VARCHAR(40) NOT NULL, mime_type VARCHAR(20) NOT NULL, width INT NOT NULL, height INT NOT NULL, size_bytes INT NOT NULL, position SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, listing_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_listing_media_order ON listing_media (listing_id, position)');
        $this->addSql('CREATE UNIQUE INDEX uniq_listing_media_file ON listing_media (file_key)');
        $this->addSql('CREATE UNIQUE INDEX uniq_listing_media_primary ON listing_media (listing_id) WHERE (is_primary)');
        $this->addSql('CREATE INDEX IDX_9CC27980D4619D1A ON listing_media (listing_id)');
        $this->addSql('ALTER TABLE listing_media ADD CONSTRAINT FK_9CC27980D4619D1A FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE RESTRICT NOT DEFERRABLE');

        // Contraintes rejouees en base (le domaine les controle aussi) : colonnes NOT NULL, donc aucun piege "NULL passe un CHECK".
        $this->addSql("ALTER TABLE listing_media ADD CONSTRAINT listing_media_mime_valid CHECK (mime_type IN ('image/jpeg', 'image/png', 'image/webp'))");
        $this->addSql('ALTER TABLE listing_media ADD CONSTRAINT listing_media_size_valid CHECK (size_bytes BETWEEN 1 AND 8388608)');
        $this->addSql('ALTER TABLE listing_media ADD CONSTRAINT listing_media_dimensions_valid CHECK (width BETWEEN 1 AND 10000 AND height BETWEEN 1 AND 10000)');
        $this->addSql('ALTER TABLE listing_media ADD CONSTRAINT listing_media_position_valid CHECK (position BETWEEN 0 AND 19)');
        $this->addSql("ALTER TABLE listing_media ADD CONSTRAINT listing_media_file_key_valid CHECK (file_key ~ '^[0-9a-f]{2}/[0-9a-f]{32}$')");

        // 20 photos au plus par annonce, meme sous concurrence : le trigger verrouille la ligne d'annonce avant de compter.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION listing_media_enforce_limit() RETURNS trigger AS $$
            BEGIN
                PERFORM 1 FROM listing WHERE id = NEW.listing_id FOR UPDATE;
                IF (SELECT COUNT(*) FROM listing_media WHERE listing_id = NEW.listing_id) >= 20 THEN
                    RAISE EXCEPTION 'listing_media_limit: at most 20 photos per listing' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql
            SQL);
        $this->addSql('CREATE TRIGGER listing_media_limit BEFORE INSERT ON listing_media FOR EACH ROW EXECUTE FUNCTION listing_media_enforce_limit()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER listing_media_limit ON listing_media');
        $this->addSql('DROP FUNCTION listing_media_enforce_limit()');
        $this->addSql('ALTER TABLE listing_media DROP CONSTRAINT FK_9CC27980D4619D1A');
        $this->addSql('DROP TABLE listing_media');
    }
}
