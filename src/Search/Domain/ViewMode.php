<?php

declare(strict_types=1);

namespace App\Search\Domain;

/** Mode d'affichage du catalogue ; "map" est branche par la tache 4.C (la liste reste la reference accessible). */
enum ViewMode: string
{
    case Grid = 'grid';
    case List = 'list';
    case Map = 'map';
}
