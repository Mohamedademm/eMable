<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 4.A (plage 4100-4199) : recherche plein texte unique (decision du commanditaire du 2026-12-20, L4-d) :
 *  - extension `unaccent` (contrib standard de PostgreSQL) ;
 *  - fonction IMMUABLE emable_search_normalize(text) : minuscules, accents retires, arabe normalise (diacritiques et tatweel retires,
 *    alef/ya/ta marbuta unifies, chiffres arabo-indiens -> ASCII, trait d'union entre deux mots remplace par une espace : la reference
 *    EM-2026-000123 est donc trouvee par son numero). La MEME fonction normalise l'index (trigger) et la requete ;
 *  - trigger du search_vector v2 : titre (A), reference (A), description (B), noms du type, de la ville et du quartier dans les 3 langues (C) ;
 *    configuration unique 'simple' (aucun dictionnaire arabe standard ; pas de racinisation : "appartements" ne trouve pas "appartement") ;
 *  - trigger sur property : changer la ville/le quartier/le type d'un bien recalcule le vecteur de ses annonces (pas de trigger sur les
 *    referentiels : renommer une ville ne reindexe pas les annonces, le filtre structure par ville reste fiable) ;
 *  - re-remplissage de tous les vecteurs par lots (idempotent : rejouable sans effet de bord).
 *
 * Aucun index supplementaire ici : un index n'est ajoute que si un EXPLAIN le justifie (voir docs et migration suivante).
 * Reversible : down() restaure le trigger du Lot 2 et re-remplit les vecteurs.
 */
final class Version41001220100000 extends AbstractMigration
{
    private const BATCH = 2000;

    public function getDescription(): string
    {
        return 'Lot 4.A : unaccent, normalisation FR/AR immuable, trigger search_vector v2 (reference, lieux, type), trigger property, reindexation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS unaccent');

        // IMMUTABLE : unaccent() est seulement STABLE (depend du dictionnaire) ; on fige le dictionnaire par son nom (regdictionary)
        // pour que la fonction soit utilisable dans un index d'expression si un jour necessaire. Les regles ne changent pas sans migration.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION emable_search_normalize(input text) RETURNS text
            LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT AS $$
                SELECT translate(
                    regexp_replace(
                        regexp_replace(
                            lower(unaccent('unaccent'::regdictionary, input)),
                            U&'[\064B-\065F\0670\0640\06D6-\06ED\061C\200C\200D\200E\200F]', '', 'g'),
                        '(?<=[[:alnum:]])-(?=[[:alnum:]])', ' ', 'g'),
                    U&'\0623\0625\0622\0671\0649\06CC\0629\0660\0661\0662\0663\0664\0665\0666\0667\0668\0669\06F0\06F1\06F2\06F3\06F4\06F5\06F6\06F7\06F8\06F9',
                    U&'\0627\0627\0627\0627\064A\064A\0647' || '01234567890123456789')
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION listing_update_search_vector() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                places text;
            BEGIN
                SELECT concat_ws(' ', t.name_fr, t.name_ar, t.name_en, c.name_fr, c.name_ar, c.name_en, d.name_fr, d.name_ar, d.name_en)
                  INTO places
                  FROM property p
                  JOIN property_type t ON t.id = p.type_id
                  JOIN city c ON c.id = p.city_id
                  LEFT JOIN district d ON d.id = p.district_id
                 WHERE p.id = NEW.property_id;

                NEW.search_vector := setweight(to_tsvector('simple', emable_search_normalize(coalesce(NEW.title, ''))), 'A')
                    || setweight(to_tsvector('simple', emable_search_normalize(coalesce(NEW.reference, ''))), 'A')
                    || setweight(to_tsvector('simple', emable_search_normalize(coalesce(NEW.description, ''))), 'B')
                    || setweight(to_tsvector('simple', emable_search_normalize(coalesce(places, ''))), 'C');
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('DROP TRIGGER IF EXISTS listing_search_vector ON listing');
        $this->addSql('CREATE TRIGGER listing_search_vector BEFORE INSERT OR UPDATE OF title, description, reference, property_id ON listing FOR EACH ROW EXECUTE FUNCTION listing_update_search_vector()');

        // Un changement de lieu ou de type d'un bien relance le trigger de ses annonces (UPDATE ... SET title = title : meme valeur, mais la colonne
        // figure dans la liste de l'UPDATE, ce qui declenche le trigger ci-dessus).
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION property_reindex_listings() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE listing SET title = title WHERE property_id = NEW.id;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('DROP TRIGGER IF EXISTS property_reindex_listings ON property');
        $this->addSql('CREATE TRIGGER property_reindex_listings AFTER UPDATE OF type_id, city_id, district_id ON property FOR EACH ROW WHEN (OLD.type_id IS DISTINCT FROM NEW.type_id OR OLD.city_id IS DISTINCT FROM NEW.city_id OR OLD.district_id IS DISTINCT FROM NEW.district_id) EXECUTE FUNCTION property_reindex_listings()');
    }

    /** Re-remplit les vecteurs existants, par lots (idempotent). */
    public function postUp(Schema $schema): void
    {
        $this->reindex();
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS property_reindex_listings ON property');
        $this->addSql('DROP FUNCTION IF EXISTS property_reindex_listings()');
        $this->addSql('DROP TRIGGER IF EXISTS listing_search_vector ON listing');
        // Trigger du Lot 2 (titre A, description B, sans normalisation).
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION listing_update_search_vector() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.search_vector := setweight(to_tsvector('simple', coalesce(NEW.title, '')), 'A')
                    || setweight(to_tsvector('simple', coalesce(NEW.description, '')), 'B');
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER listing_search_vector BEFORE INSERT OR UPDATE OF title, description ON listing FOR EACH ROW EXECUTE FUNCTION listing_update_search_vector()');
        $this->addSql('DROP FUNCTION IF EXISTS emable_search_normalize(text)');
        // L'extension unaccent n'est pas supprimee : d'autres objets ont pu s'y appuyer.
    }

    public function postDown(Schema $schema): void
    {
        $this->reindex();
    }

    private function reindex(): void
    {
        $last = '00000000-0000-0000-0000-000000000000';
        while (true) {
            $ids = $this->connection->fetchFirstColumn('SELECT id FROM listing WHERE id > :last ORDER BY id LIMIT '.self::BATCH, ['last' => $last]);
            if ([] === $ids) {
                return;
            }
            $this->connection->executeStatement('UPDATE listing SET title = title WHERE id >= :first AND id <= :last', ['first' => $ids[0], 'last' => $ids[array_key_last($ids)]]);
            $last = (string) $ids[array_key_last($ids)];
        }
    }
}
