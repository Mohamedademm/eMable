<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

/**
 * Lit UNIQUEMENT l'orientation (1 a 8) d'un JPEG, pour la conserver visuellement avant que le re-encodage
 * ne supprime tout l'EXIF. Analyseur minimal et borne (aucune extension exif, aucune lecture du reste :
 * les coordonnees GPS ne sont jamais lues, seulement jetees par le re-encodage). Toute anomalie => 1.
 */
final class ExifOrientation
{
    private const MAX_SEGMENTS = 64;
    private const MAX_ENTRIES = 256;

    public static function read(string $jpeg): int
    {
        $length = \strlen($jpeg);
        if ($length < 4 || "\xFF\xD8" !== substr($jpeg, 0, 2)) {
            return 1;
        }

        $offset = 2;
        for ($segment = 0; $segment < self::MAX_SEGMENTS && $offset + 4 <= $length; ++$segment) {
            if ("\xFF" !== $jpeg[$offset]) {
                return 1;
            }
            $marker = \ord($jpeg[$offset + 1]);
            if (0xFF === $marker) {
                ++$offset;

                continue;
            }
            // Debut des donnees d'image (SOS) ou fin : plus de metadonnees apres.
            if (0xDA === $marker || 0xD9 === $marker) {
                return 1;
            }
            $size = (\ord($jpeg[$offset + 2]) << 8) | \ord($jpeg[$offset + 3]);
            if ($size < 2 || $offset + 2 + $size > $length) {
                return 1;
            }
            if (0xE1 === $marker && 'Exif'."\0\0" === substr($jpeg, $offset + 4, 6)) {
                return self::fromTiff(substr($jpeg, $offset + 10, $size - 8));
            }
            $offset += 2 + $size;
        }

        return 1;
    }

    private static function fromTiff(string $tiff): int
    {
        if (\strlen($tiff) < 8) {
            return 1;
        }
        $little = match (substr($tiff, 0, 2)) {
            'II' => true,
            'MM' => false,
            default => null,
        };
        if (null === $little || 42 !== self::unpack($tiff, 2, 2, $little)) {
            return 1;
        }

        $ifd = self::unpack($tiff, 4, 4, $little);
        if (null === $ifd) {
            return 1;
        }
        $count = self::unpack($tiff, $ifd, 2, $little);
        if (null === $count || $count > self::MAX_ENTRIES) {
            return 1;
        }

        for ($i = 0; $i < $count; ++$i) {
            $entry = $ifd + 2 + $i * 12;
            if (0x0112 !== self::unpack($tiff, $entry, 2, $little)) {
                continue;
            }
            // Type SHORT, une valeur, stockee en ligne dans l'entree.
            if (3 !== self::unpack($tiff, $entry + 2, 2, $little) || 1 !== self::unpack($tiff, $entry + 4, 4, $little)) {
                return 1;
            }
            $value = self::unpack($tiff, $entry + 8, 2, $little);

            return null !== $value && $value >= 1 && $value <= 8 ? $value : 1;
        }

        return 1;
    }

    private static function unpack(string $data, int $offset, int $size, bool $little): ?int
    {
        if ($offset < 0 || $offset + $size > \strlen($data)) {
            return null;
        }
        $value = 0;
        for ($i = 0; $i < $size; ++$i) {
            $byte = \ord($data[$offset + ($little ? $size - 1 - $i : $i)]);
            $value = ($value << 8) | $byte;
        }

        return $value;
    }
}
