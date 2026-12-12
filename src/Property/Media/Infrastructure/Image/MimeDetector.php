<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

/**
 * Type REEL d'un fichier, lu dans son CONTENU (jamais l'extension ni le Content-Type client).
 *
 * Utilise finfo (libmagic) quand l'extension fileinfo est chargee ; sinon repli sur les signatures
 * binaires des trois formats autorises. Dans les deux cas ImageInspector recoupe le resultat avec
 * l'en-tete lu par getimagesizefromstring, et GdImageProcessor re-encode l'image : un fichier qui
 * n'est pas vraiment une image ne passe jamais.
 */
class MimeDetector
{
    public function detect(string $bytes): ?string
    {
        return class_exists(\finfo::class) ? $this->withFinfo($bytes) : $this->withSignature($bytes);
    }

    public function withFinfo(string $bytes): ?string
    {
        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($bytes);

        return \is_string($mime) && '' !== $mime ? $mime : null;
    }

    public function withSignature(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (\strlen($bytes) >= 12 && 'RIFF' === substr($bytes, 0, 4) && 'WEBP' === substr($bytes, 8, 4)) {
            return 'image/webp';
        }

        return null;
    }
}
