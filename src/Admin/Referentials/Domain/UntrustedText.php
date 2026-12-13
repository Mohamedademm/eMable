<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Domain;

/**
 * Assainissement d'un texte venu d'un fichier (valeur fautive d'un rapport d'import, L3-h) : caracteres de controle,
 * marques et controles bidirectionnels, caracteres de largeur nulle et BOM sont RETIRES (ils falsifient l'affichage ou
 * s'echappent dans un tableur) ; une sequence UTF-8 invalide est nettoyee. Applique avant stockage, rappele a l'export.
 */
final class UntrustedText
{
    private const UNSAFE = '~[\p{Cc}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]~u';

    public static function clean(string $value): string
    {
        return (string) preg_replace(self::UNSAFE, '', mb_scrub($value, 'UTF-8'));
    }
}
