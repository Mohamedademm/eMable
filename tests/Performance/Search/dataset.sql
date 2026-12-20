-- Jeu de donnees de charge du module Search (tache 4.A) : 100 000 annonces publiees (+ ~15 % d'autres statuts).
-- A EXECUTER UNIQUEMENT sur une base jetable locale (voir run.sh) : jamais en production, jamais sur la base de dev/test.
-- Donnees purement synthetiques ; e-mail @example.test ; aucune coordonnee reelle d'un bien.
\set ON_ERROR_STOP on
BEGIN;

INSERT INTO app_user (id, email, roles, locale, created_at, session_version, backup_code_hashes, email_notifications)
VALUES ('00000000-0000-4000-8000-000000000001', 'perf-owner@example.test', '[]', 'fr', now(), 0, '[]', false)
ON CONFLICT DO NOTHING;

-- Les triggers (vecteur de recherche) restent ACTIFS : la charge mesure aussi le cout d'indexation realiste.
INSERT INTO property (id, latitude, longitude, hide_exact_address, living_area, land_area, rooms, bedrooms, bathrooms,
                      new_build, updated_at, reference, created_at, type_id, city_id, district_id, owner_id)
SELECT gen_random_uuid(),
       36.0 + random() * 1.5, 9.5 + random() * 1.5, true,
       30 + (random() * 300)::int, NULL,
       1 + (random() * 6)::int, (random() * 5)::int, (random() * 3)::int,
       random() < 0.1, now(), format('EP-2026-%s', lpad(g::text, 6, '0')), now() - (random() * 400 || ' days')::interval,
       (SELECT id FROM property_type ORDER BY md5(g::text || 't') LIMIT 1),
       (SELECT id FROM city ORDER BY md5(g::text || 'c') LIMIT 1),
       NULL,
       '00000000-0000-4000-8000-000000000001'
FROM generate_series(1, 115000) g;

-- District : un bien sur deux, un quartier de sa ville si elle en a.
UPDATE property p SET district_id = d.id
FROM (SELECT DISTINCT ON (city_id) city_id, id FROM district ORDER BY city_id, id) d
WHERE d.city_id = p.city_id AND random() < 0.5;

INSERT INTO listing (id, status, title, description, price_mode, price_amount, price_currency, rent_period,
                     published_at, expires_at, updated_at, version, operation, reference, created_at, property_id)
SELECT gen_random_uuid(),
       CASE WHEN n <= 100000 THEN 'published' WHEN n <= 105000 THEN 'expired' WHEN n <= 108000 THEN 'reserved' WHEN n <= 111000 THEN 'archived' ELSE 'draft' END,
       (ARRAY['Appartement S+2 lumineux','Villa avec jardin','Studio meuble centre ville','Terrain constructible','Local commercial','Duplex vue mer'])[1 + (n % 6)] || ' ' || n,
       'Bien proche des commerces, ecoles et transports. Reference interne ' || n || '. Quartier calme et residentiel.',
       'fixed', op.price, 'TND', CASE WHEN op.operation = 'rent' THEN 'month' END,
       CASE WHEN n <= 111000 THEN pub.at END,
       CASE WHEN n <= 111000 THEN pub.at + (31 + ((p.n * 104729) % 60000) / 1000.0 || ' days')::interval END,
       now(), 1, op.operation, format('EM-2026-%s', lpad(n::text, 6, '0')), now(), p.id
FROM (SELECT id, row_number() OVER (ORDER BY id) AS n FROM property) p
CROSS JOIN LATERAL (SELECT now() - (((p.n * 7919) % 100000) / 1000.0 || ' days')::interval AS at) pub
CROSS JOIN LATERAL (SELECT CASE WHEN p.n % 3 = 0 THEN 'rent' ELSE 'sale' END AS operation,
                           CASE WHEN p.n % 3 = 0 THEN (300 + (random() * 3000)::int) * 1000
                                ELSE (50000 + (random() * 900000)::int) * 1000 END AS price) op
WHERE p.n <= 115000;

-- Photo principale pour 60 % des annonces.
INSERT INTO listing_media (id, is_primary, caption, file_key, mime_type, width, height, size_bytes, position, created_at, listing_id)
SELECT gen_random_uuid(), true, NULL, 'ab/' || replace(gen_random_uuid()::text, '-', ''), 'image/jpeg', 800, 600, 1000, 0, now(), l.id
FROM listing l WHERE random() < 0.6;

-- Equipements : 3 par bien en moyenne.
INSERT INTO property_amenity (property_id, amenity_id)
SELECT DISTINCT p.id, a.id FROM property p JOIN amenity a ON random() < 0.2;

COMMIT;
ANALYZE;
SELECT status, count(*) FROM listing GROUP BY status ORDER BY 2 DESC;
