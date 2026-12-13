<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

/**
 * Neutralisation de l'injection de formules (CSV injection, L3-h) : une cellule qui commence par `=`, `+`, `-` ou `@`
 * (ou par une tabulation / un retour chariot, que certains tableurs ignorent avant le signe) est preceee d'une apostrophe,
 * pour qu'Excel, LibreOffice ou Sheets l'affichent comme du TEXTE. S'applique a TOUT texte venu d'un fichier ou d'un
 * utilisateur et ecrit dans un export ou un rapport.
 */
final class CsvCell
{
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    public static function safe(string $value): string
    {
        // Le premier caractere significatif compte : des espaces ou controles de tete ne desarment pas la formule.
        $probe = ltrim($value, " \0\x0B\n");
        if ('' !== $probe && \in_array($probe[0], self::TRIGGERS, true)) {
            return "'".$value;
        }

        return $value;
    }
}
