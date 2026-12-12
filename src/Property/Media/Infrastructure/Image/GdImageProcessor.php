<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;

/**
 * Re-encodage GD : decode l'image, applique l'orientation EXIF, la reduit si besoin, puis l'ENCODE de nouveau.
 * Le fichier stocke est une production de GD, pas une copie de l'envoi : EXIF/GPS, commentaires, profils,
 * donnees ajoutees apres la fin de l'image (fichier polyglotte) ne survivent pas.
 *
 * Tout avertissement de GD (fichier tronque ou corrompu) est traite comme une erreur : on ne stocke pas d'image abimee.
 */
final class GdImageProcessor
{
    private const JPEG_QUALITY = 85;
    private const WEBP_QUALITY = 85;

    /**
     * Image stockee : orientation appliquee, metadonnees supprimees, cote <= STORED_MAX_SIDE.
     *
     * @throws MediaError
     */
    public function normalize(string $bytes, InspectedImage $inspected): ProcessedImage
    {
        $image = $this->decode($bytes);

        if ('image/jpeg' === $inspected->mimeType) {
            $image = $this->orient($image, ExifOrientation::read($bytes));
        }

        return $this->finish($image, $inspected->mimeType, MediaPolicy::STORED_MAX_SIDE);
    }

    /**
     * Variante reduite d'une image DEJA normalisee (jamais agrandie).
     *
     * @throws MediaError
     */
    public function resize(string $bytes, string $mimeType, int $maxSide): ProcessedImage
    {
        if (!isset(MediaPolicy::ALLOWED_TYPES[$mimeType])) {
            throw MediaError::typeNotAllowed();
        }

        return $this->finish($this->decode($bytes), $mimeType, $maxSide);
    }

    private function decode(string $bytes): \GdImage
    {
        // libjpeg decode un JPEG tronque SANS avertissement (image grise a moitie) : sans marqueur de fin (EOI),
        // le fichier est incomplet. Le marqueur ne peut pas apparaitre dans les donnees compressees (octet FF toujours suivi de 00).
        if (str_starts_with($bytes, "\xFF\xD8") && !str_contains($bytes, "\xFF\xD9")) {
            throw MediaError::unreadable();
        }

        $image = $this->quiet(static fn () => imagecreatefromstring($bytes));
        if (!$image instanceof \GdImage) {
            throw MediaError::unreadable();
        }
        if (!imageistruecolor($image)) {
            $this->quiet(static fn () => imagepalettetotruecolor($image));
        }

        return $image;
    }

    private function orient(\GdImage $image, int $orientation): \GdImage
    {
        // Les rotations exif sont des rotations horaires pour AFFICHER l'image ; imagerotate tourne dans le sens anti-horaire.
        return match ($orientation) {
            2 => $this->flip($image, \IMG_FLIP_HORIZONTAL),
            3 => $this->rotate($image, 180),
            4 => $this->flip($image, \IMG_FLIP_VERTICAL),
            5 => $this->rotate($this->flip($image, \IMG_FLIP_HORIZONTAL), 90),
            6 => $this->rotate($image, 270),
            7 => $this->rotate($this->flip($image, \IMG_FLIP_HORIZONTAL), 270),
            8 => $this->rotate($image, 90),
            default => $image,
        };
    }

    private function flip(\GdImage $image, int $mode): \GdImage
    {
        $this->quiet(static fn () => imageflip($image, $mode));

        return $image;
    }

    private function rotate(\GdImage $image, int $counterClockwiseDegrees): \GdImage
    {
        $rotated = $this->quiet(static fn () => imagerotate($image, $counterClockwiseDegrees, 0));
        if (!$rotated instanceof \GdImage) {
            throw MediaError::unreadable();
        }
        imagesavealpha($rotated, true);

        return $rotated;
    }

    private function finish(\GdImage $image, string $mimeType, int $maxSide): ProcessedImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        if ($width > $maxSide || $height > $maxSide) {
            $ratio = $maxSide / max($width, $height);
            $newWidth = max(1, (int) round($width * $ratio));
            $newHeight = max(1, (int) round($height * $ratio));
            $image = $this->scale($image, $width, $height, $newWidth, $newHeight);
            $width = $newWidth;
            $height = $newHeight;
        }

        return new ProcessedImage($this->encode($image, $mimeType), $mimeType, $width, $height);
    }

    private function scale(\GdImage $source, int $width, int $height, int $newWidth, int $newHeight): \GdImage
    {
        $target = imagecreatetruecolor(max(1, $newWidth), max(1, $newHeight));
        // Conserve la transparence (PNG/WebP) : fond transparent, pas de melange avec du noir.
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 0, 0, 0, 127));
        $this->quiet(static fn () => imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height));

        return $target;
    }

    private function encode(\GdImage $image, string $mimeType): string
    {
        $encoded = $this->quiet(static function () use ($image, $mimeType): string|false {
            ob_start();
            try {
                $ok = match ($mimeType) {
                    'image/jpeg' => imagejpeg($image, null, self::JPEG_QUALITY),
                    'image/png' => self::encodePng($image),
                    'image/webp' => self::encodeWebp($image),
                    default => false,
                };

                return $ok ? (string) ob_get_contents() : false;
            } finally {
                ob_end_clean();
            }
        });

        if (!\is_string($encoded) || '' === $encoded || \strlen($encoded) > MediaPolicy::MAX_BYTES) {
            throw '' === $encoded || false === $encoded ? MediaError::unreadable() : MediaError::tooLarge();
        }

        return $encoded;
    }

    private static function encodePng(\GdImage $image): bool
    {
        imagesavealpha($image, true);

        return imagepng($image, null, 6);
    }

    private static function encodeWebp(\GdImage $image): bool
    {
        imagesavealpha($image, true);

        return imagewebp($image, null, self::WEBP_QUALITY);
    }

    /**
     * Execute $operation en transformant tout avertissement PHP/GD en MediaError::unreadable().
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function quiet(callable $operation): mixed
    {
        set_error_handler(static function (int $level, string $message): bool {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            return $operation();
        } catch (\ErrorException) {
            throw MediaError::unreadable();
        } finally {
            restore_error_handler();
        }
    }
}
