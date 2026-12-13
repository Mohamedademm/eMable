<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

/**
 * Quotas d'ecriture du parcours proprietaire (L3-n). La valeur est le suffixe de l'action d'audit
 * (shared.write.throttled) et la cle de la limite dans le contexte d'audit.
 */
enum WriteQuota: string
{
    /** Creation d'un brouillon (assistant) et duplication : un jeton par demande. */
    case Draft = 'draft';
    /** Envoi de photos : un jeton par photo. */
    case PhotoUpload = 'photo_upload';
    /** Suppression de photos : un jeton par demande. */
    case PhotoDelete = 'photo_delete';
    /** Actions de cycle de vie du proprietaire (soumettre, archiver, reserver, vendre, renouveler...) : un jeton par demande. */
    case Lifecycle = 'lifecycle';
}
