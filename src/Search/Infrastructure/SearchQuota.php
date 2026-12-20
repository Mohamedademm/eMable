<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

/** Quotas des lectures publiques (L4-n), comptes PAR ADRESSE IP. */
enum SearchQuota: string
{
    /** Catalogue : 60 par minute. */
    case Catalog = 'catalog';
    /** Recherche textuelle (parametre q) : 20 par minute, en plus du catalogue. */
    case Text = 'text';
    /** Recherche par reference exacte : 10 par minute (contre l'enumeration). */
    case Reference = 'reference';
    /** Donnees de carte (map.json, tache 4.C) : 30 par minute. */
    case Map = 'map';
    /** Autocompletion : 30 par minute. */
    case Suggest = 'suggest';
}
