<?php

declare(strict_types=1);

namespace App\Tests\Support\Media;

/**
 * Images de test FABRIQUEES dans les tests (aucun fichier binaire dans le depot) : JPEG/PNG/WebP via GD, puis
 * metadonnees injectees a la main (EXIF avec GPS et orientation, commentaire, blocs PNG texte), fichiers
 * hostiles (PHP deguise, polyglotte, bombe de decompression, trop gros).
 */
final class ImageFixtures
{
    /** Marqueurs reperables dans les octets stockes : ils ne doivent JAMAIS y survivre. */
    public const SECRET_COMMENT = 'SECRET-COMMENT-d41d8cd98f00';
    public const PHP_PAYLOAD = '<?php system($_GET["c"]); ?>';

    /**
     * Image a quatre quadrants : rouge (haut-gauche), vert (haut-droite), bleu (bas-gauche), jaune (bas-droite).
     * Permet de verifier le SENS d'une rotation en lisant les pixels.
     */
    public static function quadrants(int $width = 80, int $height = 40): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        $colors = [
            [255, 0, 0, 0, 0],
            [0, 255, 0, 1, 0],
            [0, 0, 255, 0, 1],
            [255, 255, 0, 1, 1],
        ];
        foreach ($colors as [$r, $g, $b, $col, $row]) {
            imagefilledrectangle($image, (int) ($col * $width / 2), (int) ($row * $height / 2), (int) (($col + 1) * $width / 2) - 1, (int) (($row + 1) * $height / 2) - 1, (int) imagecolorallocate($image, $r, $g, $b));
        }

        return $image;
    }

    public static function jpeg(int $width = 80, int $height = 40): string
    {
        return self::encode(self::quadrants($width, $height), 'jpeg');
    }

    public static function png(int $width = 80, int $height = 40): string
    {
        return self::encode(self::quadrants($width, $height), 'png');
    }

    public static function webp(int $width = 80, int $height = 40): string
    {
        return self::encode(self::quadrants($width, $height), 'webp');
    }

    public static function gif(): string
    {
        return self::encode(self::quadrants(20, 20), 'gif');
    }

    /**
     * PNG a moitie transparent (alpha 127 en haut, opaque en bas).
     */
    public static function transparentPng(int $width = 40, int $height = 40): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 0, (int) ($height / 2), $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 200, 10, 10, 0));

        return self::encode($image, 'png');
    }

    /**
     * JPEG portant un EXIF COMPLET : orientation, coordonnees GPS (36 deg 48' 31.5" N, 10 deg 10' 50" E), plus un commentaire.
     */
    public static function jpegWithGps(int $orientation = 1, int $width = 80, int $height = 40): string
    {
        return self::injectAfterSoi(self::jpeg($width, $height), self::exifSegment($orientation).self::commentSegment(self::SECRET_COMMENT));
    }

    /**
     * Octets de l'EXIF GPS tels qu'ils figurent dans le fichier d'entree (pour prouver que le test est significatif).
     */
    public static function gpsLatitudeBytes(): string
    {
        return pack('V6', 36, 1, 48, 1, 315, 10);
    }

    /**
     * PNG portant des blocs de metadonnees (tEXt, iTXt, eXIf) inseres avant les donnees d'image.
     */
    public static function pngWithMetadata(): string
    {
        $png = self::png();
        $chunks = self::chunk('tEXt', 'Comment'."\0".self::SECRET_COMMENT)
            .self::chunk('iTXt', 'Location'."\0\0\0\0\0".'GPS 36.8 10.1')
            .self::chunk('eXIf', "MM\0*\0\0\0\x08\0\0\0\0\0\0");
        $position = strpos($png, 'IDAT') - 4;

        return substr($png, 0, $position).$chunks.substr($png, $position);
    }

    /**
     * Vrai JPEG suivi de code PHP (fichier polyglotte) : un fichier qui est une image ET un script.
     */
    public static function polyglotJpeg(): string
    {
        return self::jpeg().self::PHP_PAYLOAD;
    }

    /**
     * Vrai JPEG dont un commentaire contient du code PHP.
     */
    public static function jpegWithPhpComment(): string
    {
        return self::injectAfterSoi(self::jpeg(), self::commentSegment(self::PHP_PAYLOAD));
    }

    public static function phpScript(): string
    {
        return self::PHP_PAYLOAD."\n";
    }

    public static function svgWithScript(): string
    {
        return '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(document.cookie)</script></svg>';
    }

    /**
     * Fichier trop gros mais "valide" (un vrai JPEG complete par du remplissage) : plus de 8 Mo.
     */
    public static function oversizedJpeg(int $extraBytes = 1): string
    {
        // Une seule grande chaine (str_pad) : le jeu de tests complet tourne sous memory_limit = 128 Mo.
        return str_pad(self::jpeg(), 8 * 1024 * 1024 + $extraBytes, "\0");
    }

    /**
     * Petit PNG structurellement valide qui DECLARE des dimensions gigantesques (aucun pixel reel) :
     * decompression bomb. Seul l'en-tete est lu ; decoder ce fichier tenterait d'allouer width*height*4 octets.
     */
    public static function pngDeclaring(int $width, int $height): string
    {
        $header = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1A\n".self::chunk('IHDR', $header).self::chunk('IDAT', "\x78\x9C\x63\x00\x00\x00\x01\x00\x01").self::chunk('IEND', '');
    }

    /**
     * Coupe un fichier a la moitie (telechargement interrompu).
     */
    public static function truncated(string $bytes): string
    {
        return substr($bytes, 0, (int) (\strlen($bytes) / 2));
    }

    /**
     * Ecrit $bytes dans un fichier temporaire portant le NOM donne (le nom ne doit jamais compter) ; retourne le chemin.
     */
    public static function tempFile(string $bytes, string $name): string
    {
        $directory = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'emable-media-'.bin2hex(random_bytes(6));
        mkdir($directory, 0o700, true);
        $path = $directory.\DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, $bytes);

        return $path;
    }

    public static function removeTempFile(string $path): void
    {
        @unlink($path);
        @rmdir(\dirname($path));
    }

    /**
     * Marqueurs des segments d'un JPEG, jusqu'au debut des donnees d'image (SOS).
     *
     * @return list<int>
     */
    public static function jpegMarkers(string $jpeg): array
    {
        $markers = [];
        $offset = 2;
        while ($offset + 4 <= \strlen($jpeg) && "\xFF" === $jpeg[$offset]) {
            $marker = \ord($jpeg[$offset + 1]);
            $markers[] = $marker;
            if (0xDA === $marker) {
                break;
            }
            $offset += 2 + ((\ord($jpeg[$offset + 2]) << 8) | \ord($jpeg[$offset + 3]));
        }

        return $markers;
    }

    /**
     * @return list<string> types des blocs d'un PNG
     */
    public static function pngChunkTypes(string $png): array
    {
        $types = [];
        $offset = 8;
        while ($offset + 8 <= \strlen($png)) {
            $header = unpack('Nlength', substr($png, $offset, 4));
            $length = false === $header ? 0 : $header['length'];
            $types[] = substr($png, $offset + 4, 4);
            $offset += 12 + $length;
        }

        return $types;
    }

    private static function encode(\GdImage $image, string $format): string
    {
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 90),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
            'gif' => imagegif($image),
            default => throw new \InvalidArgumentException('Unknown fixture format '.$format),
        };

        return (string) ob_get_clean();
    }

    private static function injectAfterSoi(string $jpeg, string $segments): string
    {
        return substr($jpeg, 0, 2).$segments.substr($jpeg, 2);
    }

    private static function commentSegment(string $text): string
    {
        return "\xFF\xFE".pack('n', \strlen($text) + 2).$text;
    }

    private static function exifSegment(int $orientation): string
    {
        // TIFF petit-boutiste : IFD0 (orientation + pointeur GPS) a l'offset 8, IFD GPS a 38, donnees rationnelles a 92 et 116.
        $tiff = 'II'.pack('vV', 42, 8)
            .pack('v', 2)
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            .pack('vvVV', 0x8825, 4, 1, 38)
            .pack('V', 0)
            .pack('v', 4)
            .pack('vvV', 1, 2, 2)."N\0\0\0"
            .pack('vvVV', 2, 5, 3, 92)
            .pack('vvV', 3, 2, 2)."E\0\0\0"
            .pack('vvVV', 4, 5, 3, 116)
            .pack('V', 0)
            .pack('V6', 36, 1, 48, 1, 315, 10)
            .pack('V6', 10, 1, 10, 1, 50, 1);
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', \strlen($payload) + 2).$payload;
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
