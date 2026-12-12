<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;

/**
 * Controle d'un fichier envoye AVANT tout decodage : taille, type reel, coherence type/en-tete, dimensions.
 *
 * Les dimensions viennent de l'en-tete (getimagesizefromstring ne decode pas l'image) : une "bombe de
 * decompression" (petit fichier, 60 000 x 60 000 pixels) est refusee sans jamais allouer sa memoire.
 */
final class ImageInspector
{
    public function __construct(private readonly MimeDetector $mimeDetector)
    {
    }

    /**
     * @throws MediaError
     */
    public function inspect(string $bytes): InspectedImage
    {
        $size = \strlen($bytes);
        if (0 === $size) {
            throw MediaError::empty();
        }
        if ($size > MediaPolicy::MAX_BYTES) {
            throw MediaError::tooLarge();
        }

        $mime = $this->mimeDetector->detect($bytes);
        if (null === $mime || !isset(MediaPolicy::ALLOWED_TYPES[$mime])) {
            throw MediaError::typeNotAllowed();
        }

        $header = $this->header($bytes);
        // Le type annonce par l'en-tete d'image doit etre celui du contenu (un fichier qui se presente
        // comme deux formats est refuse).
        if (image_type_to_mime_type($header[2]) !== $mime) {
            throw MediaError::typeNotAllowed();
        }

        [$width, $height] = [$header[0], $header[1]];
        if ($width < 1 || $height < 1) {
            throw MediaError::unreadable();
        }
        if ($width > MediaPolicy::MAX_SIDE || $height > MediaPolicy::MAX_SIDE || $width * $height > MediaPolicy::MAX_PIXELS) {
            throw MediaError::dimensionsTooLarge();
        }
        if (!self::memoryAllows($width * $height)) {
            throw MediaError::dimensionsTooLarge();
        }

        return new InspectedImage($mime, $width, $height);
    }

    /**
     * Estime la memoire du pire cas du traitement (image decodee + copie tournee : 4 octets par pixel, deux fois)
     * et la compare a ce qui reste sous memory_limit : mieux vaut refuser proprement que tuer le processus.
     */
    public static function memoryAllows(int $pixels): bool
    {
        $limit = self::memoryLimitBytes();
        if (null === $limit) {
            return true;
        }

        return $pixels * 4 * 2 <= $limit - memory_get_usage(true);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     *
     * @throws MediaError
     */
    private function header(string $bytes): array
    {
        set_error_handler(static function (int $level, string $message): bool {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            $info = getimagesizefromstring($bytes);
        } catch (\ErrorException) {
            $info = false;
        } finally {
            restore_error_handler();
        }

        if (false === $info) {
            throw MediaError::unreadable();
        }

        return [$info[0], $info[1], $info[2]];
    }

    private static function memoryLimitBytes(): ?int
    {
        $raw = trim((string) \ini_get('memory_limit'));
        if ('' === $raw || '-1' === $raw) {
            return null;
        }
        $value = (int) $raw;
        $unit = strtolower(substr($raw, -1));

        return match ($unit) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
