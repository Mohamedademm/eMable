<?php

declare(strict_types=1);

/**
 * Verifie que TOUTES les cles de traduction citees par les gabarits du back-office (templates/admin, templates/notification,
 * templates/email/moderation) et par le code des taches 3.0 a 3.C2 existent dans les trois langues (fr, ar, en), sans valeur
 * vide. Les prefixes dynamiques sont developpes a partir des enumerations du code (voir CitedKeys::expand()).
 *
 * Usage : php tests/Unit/Translation/check-cited-keys.php [--list]
 *   --list  affiche aussi chaque cle citee et l'endroit qui la cite
 * Code de sortie : 0 = tout est traduit, 1 = cle manquante ou prefixe dynamique inconnu.
 */

use App\Tests\Unit\Translation\Support\CitedKeys;
use App\Tests\Unit\Translation\Support\TranslationCatalog;

require \dirname(__DIR__, 3).'/vendor/autoload.php';

$list = \in_array('--list', $_SERVER['argv'] ?? [], true);
$cited = CitedKeys::collect();
$problems = 0;
$total = 0;

foreach ($cited['keys'] as $domain => $keys) {
    foreach ($keys as $key => $origins) {
        ++$total;
        if ($list) {
            echo \sprintf("%-10s %s  <- %s\n", $domain, $key, implode(', ', \array_slice($origins, 0, 2)));
        }
        foreach (TranslationCatalog::LOCALES as $locale) {
            if (!TranslationCatalog::has($domain, $locale, $key)) {
                ++$problems;
                echo \sprintf("MANQUANTE  %s/%s : %s  (cite par %s)\n", $domain, $locale, $key, $origins[0]);
            }
        }
    }
}
foreach ($cited['unexpanded'] as $prefix => $origins) {
    ++$problems;
    echo \sprintf("PREFIXE DYNAMIQUE INCONNU  %s  (cite par %s) : ajoutez-le a CitedKeys::expand()\n", $prefix, $origins[0]);
}

echo \sprintf("%d cles citees, %d probleme(s).\n", $total, $problems);
exit($problems > 0 ? 1 : 0);
