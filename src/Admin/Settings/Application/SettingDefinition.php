<?php

declare(strict_types=1);

namespace App\Admin\Settings\Application;

use App\Admin\Settings\Domain\SettingType;

/**
 * Declaration d'un parametre : type, valeur par defaut, bornes, secret oui/non (L3-i).
 */
final readonly class SettingDefinition
{
    /**
     * @param string       $default valeur par defaut serialisee
     * @param list<string> $options valeurs permises (type enum)
     */
    public function __construct(
        public string $key,
        public SettingType $type,
        public string $default,
        public ?int $min = null,
        public ?int $max = null,
        public array $options = [],
        public bool $secret = false,
    ) {
    }

    public function labelKey(): string
    {
        return 'admin.settings.key.'.$this->key;
    }
}
