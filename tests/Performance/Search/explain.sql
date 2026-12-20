-- EXPLAIN (ANALYZE, BUFFERS) des requetes typiques du catalogue (memes clauses que CriteriaSql / PublicListingColumns).
-- Parametres figes : \set now ... ; a rejouer sur la base jetable de run.sh uniquement.
\set ON_ERROR_STOP on
\pset pager off
SELECT id AS city_id FROM city WHERE code = 'tunis-ville' \gset
SELECT id AS type_id FROM property_type WHERE code = 'apartment' \gset
SELECT now()::timestamp AS now \gset

\echo '== Q1 catalogue "recents" (page 1, 12 resultats)'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference, l.title, l.price_amount, l.published_at FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now'
ORDER BY l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q2 vente + ville + type, recents'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference, l.title, l.price_amount FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND l.operation = 'sale' AND p.city_id = :'city_id' AND p.type_id = :'type_id'
ORDER BY l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q3 recherche texte "appartement lumineux"'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference, ts_rank_cd(l.search_vector, websearch_to_tsquery('simple', emable_search_normalize('appartement lumineux'))) AS rank
FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND l.search_vector @@ websearch_to_tsquery('simple', emable_search_normalize('appartement lumineux'))
ORDER BY rank DESC, l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q3b recherche texte selective "terrain 645" (index GIN attendu)'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference, ts_rank_cd(l.search_vector, websearch_to_tsquery('simple', emable_search_normalize('terrain 645'))) AS rank
FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND l.search_vector @@ websearch_to_tsquery('simple', emable_search_normalize('terrain 645'))
ORDER BY rank DESC, l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q4 tri prix croissant, vente, fourchette de prix'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference, l.price_amount FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND l.operation = 'sale' AND l.price_mode = 'fixed' AND l.price_currency = 'TND' AND l.price_amount BETWEEN 200000000 AND 600000000
ORDER BY l.price_amount ASC, l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q5 compteur plafonne (LIMIT 1001) vente + ville'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT count(*) FROM (SELECT 1 FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND l.operation = 'sale' AND p.city_id = :'city_id' LIMIT 1001) c;

\echo '== Q6 bbox (coordonnees arrondies a 0,01 degre)'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now'
AND p.latitude IS NOT NULL AND p.longitude IS NOT NULL AND round(p.latitude, 2) BETWEEN 36.70 AND 36.90 AND round(p.longitude, 2) BETWEEN 10.00 AND 10.30
ORDER BY l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;

\echo '== Q7 filtre equipements (ET) + pieces'
EXPLAIN (ANALYZE, BUFFERS, COSTS OFF, TIMING OFF)
SELECT l.reference FROM listing l JOIN property p ON p.id = l.property_id
WHERE l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :'now' AND p.rooms >= 3
AND (SELECT COUNT(DISTINCT a.id) FROM property_amenity pa JOIN amenity a ON a.id = pa.amenity_id WHERE pa.property_id = p.id AND a.code IN ('parking','elevator')) = 2
ORDER BY l.published_at DESC, l.id DESC LIMIT 12 OFFSET 0;
