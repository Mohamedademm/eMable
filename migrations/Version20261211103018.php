<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Property\Infrastructure\ReferenceData\ReferenceDataLoader;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 2 : referentiels (pays, gouvernorats, villes, quartiers, types de biens, equipements), biens, annonces,
 * historiques de prix et de statut ; sequences de references ; contraintes de coherence (CHECK) ; index partiels
 * (une annonce active par bien et operation, annonces publiees) ; colonne tsvector + trigger + index GIN (Lot 4) ;
 * donnees initiales idempotentes (postUp).
 *
 * Schema genere par doctrine:migrations:diff, puis complete a la main pour ce que Doctrine ne decrit pas
 * (sequences, CHECK, trigger, methode d'index GIN).
 */
final class Version20261211103018 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 2 : catalogue immobilier (geographie, types, equipements, biens, annonces, historiques), contraintes, index partiels, tsvector, donnees initiales';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE amenity (id UUID NOT NULL, code VARCHAR(40) NOT NULL, sort_order SMALLINT DEFAULT 0 NOT NULL, active BOOLEAN DEFAULT true NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_amenity_code ON amenity (code)');
        $this->addSql('CREATE TABLE city (id UUID NOT NULL, code VARCHAR(80) NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, region_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_city_region ON city (region_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_city_code ON city (code)');
        $this->addSql('CREATE TABLE country (id UUID NOT NULL, code VARCHAR(2) NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_country_code ON country (code)');
        $this->addSql('CREATE TABLE district (id UUID NOT NULL, code VARCHAR(100) NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, city_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_district_city ON district (city_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_district_code ON district (code)');
        $this->addSql('CREATE TABLE listing (id UUID NOT NULL, status VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, description TEXT NOT NULL, price_mode VARCHAR(20) NOT NULL, price_amount BIGINT DEFAULT NULL, price_currency VARCHAR(3) DEFAULT NULL, rent_period VARCHAR(10) DEFAULT NULL, contact_name VARCHAR(120) DEFAULT NULL, contact_phone VARCHAR(30) DEFAULT NULL, contact_email VARCHAR(180) DEFAULT NULL, moderation_reason TEXT DEFAULT NULL, duplicate_fingerprint VARCHAR(64) DEFAULT NULL, submitted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, operation VARCHAR(10) NOT NULL, reference VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, property_id UUID NOT NULL, search_vector TSVECTOR DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_listing_property ON listing (property_id)');
        $this->addSql('CREATE INDEX idx_listing_status ON listing (status)');
        $this->addSql('CREATE INDEX idx_listing_fingerprint ON listing (duplicate_fingerprint)');
        $this->addSql('CREATE INDEX idx_listing_published_price ON listing (operation, price_amount) WHERE ((status)::text = \'published\'::text)');
        $this->addSql('CREATE INDEX idx_listing_published_expiry ON listing (expires_at) WHERE ((status)::text = \'published\'::text)');
        $this->addSql('CREATE UNIQUE INDEX uniq_listing_reference ON listing (reference)');
        $this->addSql('CREATE UNIQUE INDEX uniq_listing_active_per_operation ON listing (property_id, operation) WHERE ((status)::text = ANY ((ARRAY[\'draft\'::character varying, \'submitted\'::character varying, \'in_moderation\'::character varying, \'needs_correction\'::character varying, \'published\'::character varying, \'reserved\'::character varying, \'suspended\'::character varying])::text[]))');
        $this->addSql('CREATE INDEX idx_listing_search_vector ON listing USING GIN (search_vector)');
        $this->addSql('CREATE TABLE listing_status_history (id UUID NOT NULL, from_status VARCHAR(20) DEFAULT NULL, to_status VARCHAR(20) NOT NULL, transition VARCHAR(30) DEFAULT NULL, reason TEXT DEFAULT NULL, occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, listing_id UUID NOT NULL, actor_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_listing_status_history_listing_time ON listing_status_history (listing_id, occurred_at)');
        $this->addSql('CREATE INDEX IDX_EAA7BE72D4619D1A ON listing_status_history (listing_id)');
        $this->addSql('CREATE INDEX IDX_EAA7BE7210DAF24A ON listing_status_history (actor_id)');
        $this->addSql('CREATE TABLE price_history (id UUID NOT NULL, mode VARCHAR(20) NOT NULL, amount BIGINT DEFAULT NULL, currency VARCHAR(3) DEFAULT NULL, period VARCHAR(10) DEFAULT NULL, changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, listing_id UUID NOT NULL, changed_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_price_history_listing_time ON price_history (listing_id, changed_at)');
        $this->addSql('CREATE INDEX IDX_4C9CB817D4619D1A ON price_history (listing_id)');
        $this->addSql('CREATE INDEX IDX_4C9CB817828AD0A0 ON price_history (changed_by_id)');
        $this->addSql('CREATE TABLE property (id UUID NOT NULL, address_line VARCHAR(200) DEFAULT NULL, latitude NUMERIC(9, 6) DEFAULT NULL, longitude NUMERIC(9, 6) DEFAULT NULL, hide_exact_address BOOLEAN DEFAULT true NOT NULL, living_area INT DEFAULT NULL, land_area INT DEFAULT NULL, rooms SMALLINT DEFAULT NULL, bedrooms SMALLINT DEFAULT NULL, bathrooms SMALLINT DEFAULT NULL, floor SMALLINT DEFAULT NULL, year_built SMALLINT DEFAULT NULL, new_build BOOLEAN DEFAULT false NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, reference VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, type_id UUID NOT NULL, city_id UUID NOT NULL, district_id UUID DEFAULT NULL, owner_id UUID NOT NULL, organization_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_property_owner ON property (owner_id)');
        $this->addSql('CREATE INDEX idx_property_organization ON property (organization_id)');
        $this->addSql('CREATE INDEX idx_property_city_type ON property (city_id, type_id)');
        $this->addSql('CREATE INDEX idx_property_district ON property (district_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_property_reference ON property (reference)');
        $this->addSql('CREATE INDEX IDX_8BF21CDEC54C8C93 ON property (type_id)');
        $this->addSql('CREATE INDEX IDX_8BF21CDE8BAC62AF ON property (city_id)');
        $this->addSql('CREATE TABLE property_amenity (property_id UUID NOT NULL, amenity_id UUID NOT NULL, PRIMARY KEY (property_id, amenity_id))');
        $this->addSql('CREATE INDEX idx_property_amenity_amenity ON property_amenity (amenity_id)');
        $this->addSql('CREATE INDEX IDX_F2AD331B549213EC ON property_amenity (property_id)');
        $this->addSql('CREATE TABLE property_type (id UUID NOT NULL, code VARCHAR(40) NOT NULL, category VARCHAR(20) NOT NULL, sort_order SMALLINT DEFAULT 0 NOT NULL, active BOOLEAN DEFAULT true NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_property_type_code ON property_type (code)');
        $this->addSql('CREATE TABLE region (id UUID NOT NULL, code VARCHAR(12) NOT NULL, name_fr VARCHAR(160) NOT NULL, name_ar VARCHAR(160) NOT NULL, name_en VARCHAR(160) NOT NULL, country_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_region_country ON region (country_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_region_code ON region (code)');
        $this->addSql('ALTER TABLE city ADD CONSTRAINT FK_2D5B023498260155 FOREIGN KEY (region_id) REFERENCES region (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE district ADD CONSTRAINT FK_31C154878BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE listing ADD CONSTRAINT FK_CB0048D4549213EC FOREIGN KEY (property_id) REFERENCES property (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE listing_status_history ADD CONSTRAINT FK_EAA7BE72D4619D1A FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE listing_status_history ADD CONSTRAINT FK_EAA7BE7210DAF24A FOREIGN KEY (actor_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_history ADD CONSTRAINT FK_4C9CB817D4619D1A FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE price_history ADD CONSTRAINT FK_4C9CB817828AD0A0 FOREIGN KEY (changed_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT FK_8BF21CDEC54C8C93 FOREIGN KEY (type_id) REFERENCES property_type (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT FK_8BF21CDE8BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT FK_8BF21CDEB08FA272 FOREIGN KEY (district_id) REFERENCES district (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT FK_8BF21CDE7E3C61F9 FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT FK_8BF21CDE32C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property_amenity ADD CONSTRAINT FK_F2AD331B549213EC FOREIGN KEY (property_id) REFERENCES property (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE property_amenity ADD CONSTRAINT FK_F2AD331B9F9F1305 FOREIGN KEY (amenity_id) REFERENCES amenity (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE region ADD CONSTRAINT FK_F62F176F92F3E70 FOREIGN KEY (country_id) REFERENCES country (id) ON DELETE RESTRICT NOT DEFERRABLE');

        // L2-d : references publiques lisibles (EM-AAAA-NNNNNN pour les annonces, EP-AAAA-NNNNNN pour les biens), jamais deduites de l'UUID.
        // Sequences hors schema Doctrine (voir schema_filter dans config/packages/doctrine.yaml).
        $this->addSql('CREATE SEQUENCE listing_reference_seq START WITH 1 INCREMENT BY 1');
        $this->addSql('CREATE SEQUENCE property_reference_seq START WITH 1 INCREMENT BY 1');

        // Coherence verifiee par la BASE (en plus du domaine : Price, ListingStatus, ListingTransition).
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_status_valid CHECK (status IN ('draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'published', 'reserved', 'sold', 'rented', 'suspended', 'expired', 'archived', 'deleted', 'cancelled'))");
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_operation_valid CHECK (operation IN ('sale', 'rent'))");
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_rent_period_valid CHECK (rent_period IS NULL OR rent_period IN ('day', 'month', 'year'))");
        // Prix : fixe => montant > 0 + devise + (periode si et seulement si location) ; sur demande / gratuit => ni montant, ni devise, ni periode.
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_price_coherent CHECK ((price_mode = 'fixed' AND price_amount IS NOT NULL AND price_amount > 0 AND price_currency IS NOT NULL AND price_currency ~ '^[A-Z]{3}\$' AND ((operation = 'rent' AND rent_period IS NOT NULL) OR (operation = 'sale' AND rent_period IS NULL))) OR (price_mode IN ('on_request', 'free') AND price_amount IS NULL AND price_currency IS NULL AND rent_period IS NULL))");
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_status_operation_coherent CHECK ((status <> 'sold' OR operation = 'sale') AND (status <> 'rented' OR operation = 'rent'))");
        $this->addSql("ALTER TABLE listing ADD CONSTRAINT listing_published_has_start CHECK (status NOT IN ('published', 'reserved') OR published_at IS NOT NULL)");
        $this->addSql('ALTER TABLE listing ADD CONSTRAINT listing_publication_window CHECK (expires_at IS NULL OR published_at IS NULL OR expires_at > published_at)');
        $this->addSql("ALTER TABLE price_history ADD CONSTRAINT price_history_coherent CHECK ((mode = 'fixed' AND amount IS NOT NULL AND amount > 0 AND currency IS NOT NULL AND currency ~ '^[A-Z]{3}\$') OR (mode IN ('on_request', 'free') AND amount IS NULL AND currency IS NULL AND period IS NULL))");
        $this->addSql("ALTER TABLE property_type ADD CONSTRAINT property_type_category_valid CHECK (category IN ('residential', 'land', 'commercial', 'professional'))");
        $this->addSql('ALTER TABLE property ADD CONSTRAINT property_coordinates_valid CHECK ((latitude IS NULL AND longitude IS NULL) OR (latitude IS NOT NULL AND longitude IS NOT NULL AND latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180))');
        $this->addSql('ALTER TABLE property ADD CONSTRAINT property_measures_valid CHECK ((living_area IS NULL OR living_area > 0) AND (land_area IS NULL OR land_area > 0) AND (rooms IS NULL OR rooms >= 0) AND (bedrooms IS NULL OR bedrooms >= 0) AND (bathrooms IS NULL OR bathrooms >= 0))');

        // Recherche plein texte (Lot 4) : colonne preparee et tenue par un trigger (titre pondere A, description B, config 'simple' = neutre pour fr/ar/en).
        $this->addSql(<<<'SQL'
            CREATE FUNCTION listing_update_search_vector() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.search_vector := setweight(to_tsvector('simple', coalesce(NEW.title, '')), 'A')
                    || setweight(to_tsvector('simple', coalesce(NEW.description, '')), 'B');
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER listing_search_vector BEFORE INSERT OR UPDATE OF title, description ON listing FOR EACH ROW EXECUTE FUNCTION listing_update_search_vector()');
    }

    /**
     * Donnees initiales idempotentes (L2-e) : 24 gouvernorats, villes/quartiers de demonstration, types de biens, equipements.
     * Meme chargeur que les tests (ReferenceDataLoader) : jouable plusieurs fois sans doublon.
     */
    public function postUp(Schema $schema): void
    {
        (new ReferenceDataLoader($this->connection))->load();
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE city DROP CONSTRAINT FK_2D5B023498260155');
        $this->addSql('ALTER TABLE district DROP CONSTRAINT FK_31C154878BAC62AF');
        $this->addSql('ALTER TABLE listing DROP CONSTRAINT FK_CB0048D4549213EC');
        $this->addSql('ALTER TABLE listing_status_history DROP CONSTRAINT FK_EAA7BE72D4619D1A');
        $this->addSql('ALTER TABLE listing_status_history DROP CONSTRAINT FK_EAA7BE7210DAF24A');
        $this->addSql('ALTER TABLE price_history DROP CONSTRAINT FK_4C9CB817D4619D1A');
        $this->addSql('ALTER TABLE price_history DROP CONSTRAINT FK_4C9CB817828AD0A0');
        $this->addSql('ALTER TABLE property DROP CONSTRAINT FK_8BF21CDEC54C8C93');
        $this->addSql('ALTER TABLE property DROP CONSTRAINT FK_8BF21CDE8BAC62AF');
        $this->addSql('ALTER TABLE property DROP CONSTRAINT FK_8BF21CDEB08FA272');
        $this->addSql('ALTER TABLE property DROP CONSTRAINT FK_8BF21CDE7E3C61F9');
        $this->addSql('ALTER TABLE property DROP CONSTRAINT FK_8BF21CDE32C8A3DE');
        $this->addSql('ALTER TABLE property_amenity DROP CONSTRAINT FK_F2AD331B549213EC');
        $this->addSql('ALTER TABLE property_amenity DROP CONSTRAINT FK_F2AD331B9F9F1305');
        $this->addSql('ALTER TABLE region DROP CONSTRAINT FK_F62F176F92F3E70');
        $this->addSql('DROP TABLE amenity');
        $this->addSql('DROP TABLE city');
        $this->addSql('DROP TABLE country');
        $this->addSql('DROP TABLE district');
        $this->addSql('DROP TABLE listing');
        $this->addSql('DROP TABLE listing_status_history');
        $this->addSql('DROP TABLE price_history');
        $this->addSql('DROP TABLE property');
        $this->addSql('DROP TABLE property_amenity');
        $this->addSql('DROP TABLE property_type');
        $this->addSql('DROP TABLE region');
        $this->addSql('DROP FUNCTION listing_update_search_vector()');
        $this->addSql('DROP SEQUENCE listing_reference_seq');
        $this->addSql('DROP SEQUENCE property_reference_seq');
    }
}
