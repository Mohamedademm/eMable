<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

/**
 * Echappement d'une saisie utilisee dans un LIKE (L4-d) : `\`, `%` et `_` perdent leur sens de joker. A utiliser avec
 * `ESCAPE '\'` ; la valeur reste TOUJOURS un parametre lie, jamais concatenee au SQL.
 */
final class LikeEscaper
{
    private function __construct()
    {
    }

    public static function escape(string $input): string
    {
        return strtr($input, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
