<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

/**
 * Echec technique du stockage (fichier absent, disque plein, cle refusee). Jamais montre a l'utilisateur.
 */
final class MediaStorageException extends \RuntimeException
{
}
