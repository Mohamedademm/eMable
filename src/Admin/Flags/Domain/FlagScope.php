<?php

declare(strict_types=1);

namespace App\Admin\Flags\Domain;

/**
 * Portee d'une regle de drapeau (cahier §10). Priorite a l'evaluation : organisation, role, pays, puis global.
 */
enum FlagScope: string
{
    case Global = 'global';
    case Role = 'role';
    case Organization = 'organization';
    case Country = 'country';

    /** Valeur de portee non vide pour tout sauf `global`. */
    public function needsValue(): bool
    {
        return self::Global !== $this;
    }
}
