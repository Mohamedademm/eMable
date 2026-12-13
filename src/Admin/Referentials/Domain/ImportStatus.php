<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Domain;

/**
 * Etat d'un lot d'import (cahier §9, L3-h) : apercu -> validation -> confirmation.
 *  - previewed : aucune erreur, en attente de confirmation (rien n'est encore ecrit dans les referentiels) ;
 *  - invalid   : au moins une erreur (ou fichier refuse) : le lot ne peut JAMAIS etre confirme ;
 *  - applied   : confirme, ecrit en une transaction ;
 *  - cancelled : abandonne avant confirmation.
 */
enum ImportStatus: string
{
    case Previewed = 'previewed';
    case Invalid = 'invalid';
    case Applied = 'applied';
    case Cancelled = 'cancelled';
}
