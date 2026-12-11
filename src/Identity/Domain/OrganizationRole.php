<?php

declare(strict_types=1);

namespace App\Identity\Domain;

/**
 * Role d'un membre dans une organisation (stocke sur Membership).
 */
enum OrganizationRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Agent = 'agent';
    case Assistant = 'assistant';

    /**
     * Rang hierarchique (plus grand = plus de droits).
     */
    public function rank(): int
    {
        return match ($this) {
            self::Owner => 40,
            self::Manager => 30,
            self::Agent => 20,
            self::Assistant => 10,
        };
    }
}
