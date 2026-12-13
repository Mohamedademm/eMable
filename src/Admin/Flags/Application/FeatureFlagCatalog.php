<?php

declare(strict_types=1);

namespace App\Admin\Flags\Application;

/**
 * Cles de drapeaux DECLAREES en code (L3-j) : une cle absente d'ici est inconnue donc desactivee, quoi qu'il y ait en base.
 * Tout module futur masque derriere un drapeau y ajoute sa cle (avec une cle de traduction `admin.flags.key.<cle>`).
 * Un drapeau masque un MODULE ; il ne remplace jamais une permission.
 */
final class FeatureFlagCatalog
{
    /** Modules du cahier §8 non encore livres. */
    public const KEYS = ['monetization', 'cms', 'crm', 'communication'];

    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,59}$/D';

    /**
     * @param list<string> $keys
     */
    public function __construct(private readonly array $keys = self::KEYS)
    {
    }

    public function has(string $key): bool
    {
        return \in_array($key, $this->keys, true);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return $this->keys;
    }
}
