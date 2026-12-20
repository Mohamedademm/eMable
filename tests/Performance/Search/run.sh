#!/usr/bin/env bash
# Charge 100 000 annonces synthetiques dans une base JETABLE locale puis archive les EXPLAIN ANALYZE.
# Usage : tests/Performance/Search/run.sh   (Docker Postgres local requis : conteneur emable-database-1, port 5435)
# Garde-fous : refuse toute base dont le nom ne se termine pas par "_perf_search" ; jamais la production.
# Hors integration continue : ce dossier ne contient aucun fichier *Test.php (PHPUnit ne le collecte pas).
set -euo pipefail
DB="${PERF_DB:-emable_perf_search}"
CONTAINER="${PERF_CONTAINER:-emable-database-1}"
case "$DB" in *_perf_search) ;; *) echo "Refus : la base doit se terminer par _perf_search (recu : $DB)" >&2; exit 2 ;; esac
HERE="$(cd "$(dirname "$0")" && pwd)"
PSQL=(docker exec -i "$CONTAINER" psql -U emable -d "$DB" -v ON_ERROR_STOP=1)
if [ "${PERF_RESET:-0}" = "1" ] || [ "$("${PSQL[@]}" -Atc 'select count(*) from listing')" = "0" ]; then
  "${PSQL[@]}" -c 'TRUNCATE listing_media, property_amenity, listing, property CASCADE' >/dev/null
  "${PSQL[@]}" < "$HERE/dataset.sql"
fi
"${PSQL[@]}" < "$HERE/explain.sql" | tee "$HERE/explain-result.txt"
