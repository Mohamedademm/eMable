<?php

declare(strict_types=1);

namespace App\Property\Media\Domain;

/**
 * Limites des medias d'une annonce (L2-g, cahier §11.2). Rejouees en base par des CHECK / un trigger
 * (migration Lot 2.B) : une valeur change ICI et dans la migration suivante, jamais dans un seul des deux.
 */
final class MediaPolicy
{
    /** Taille maximale d'un fichier envoye (et d'un fichier stocke), en octets : 8 Mo. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Nombre maximal de photos par annonce (trigger listing_media_limit en base). */
    public const MAX_PER_LISTING = 20;

    /** Dimensions maximales d'un fichier ACCEPTE (controlees sur l'en-tete, avant tout decodage : anti decompression bomb). */
    public const MAX_SIDE = 10_000;
    public const MAX_PIXELS = 24_000_000;

    /** Cote maximal de l'image stockee (apres re-encodage) ; les variantes sont plus petites. */
    public const STORED_MAX_SIDE = 2560;

    public const CAPTION_MAX = 200;

    /** Types reels acceptes => extension de stockage. Jamais deduits du nom de fichier ni du Content-Type client. */
    public const ALLOWED_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private function __construct()
    {
    }
}
