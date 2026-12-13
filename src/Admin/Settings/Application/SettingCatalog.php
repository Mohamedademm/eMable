<?php

declare(strict_types=1);

namespace App\Admin\Settings\Application;

use App\Admin\Settings\Domain\SettingType;
use App\Property\Domain\Listing;
use App\Property\Media\Domain\MediaPolicy;

/**
 * Parametres DECLARES en code (L3-i) : une cle absente d'ici ne peut ni etre lue ni ecrite. Les bornes des medias sont
 * plafonnees par les limites TECHNIQUES (MediaPolicy, trigger en base) : un parametre ne peut qu'abaisser une limite.
 * Aucun parametre secret n'est declare au Lot 3 ; le mecanisme (secret=true : valeur masquee dans l'audit et l'ecran)
 * existe pour qu'aucune valeur sensible ne soit jamais journalisee si un cas apparaissait.
 */
final class SettingCatalog
{
    /** @var array<string, SettingDefinition> */
    private array $definitions = [];

    /**
     * @param list<SettingDefinition>|null $definitions null = catalogue du Lot 3
     */
    public function __construct(?array $definitions = null)
    {
        foreach ($definitions ?? self::lot3() as $definition) {
            $this->definitions[$definition->key] = $definition;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    public function get(string $key): ?SettingDefinition
    {
        return $this->definitions[$key] ?? null;
    }

    /**
     * @return list<SettingDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    /**
     * @return list<SettingDefinition>
     */
    private static function lot3(): array
    {
        return [
            new SettingDefinition('app.default_locale', SettingType::Enum, 'fr', options: ['fr', 'ar', 'en']),
            new SettingDefinition('listing.expiry_days', SettingType::Int, (string) Listing::DEFAULT_PUBLICATION_DAYS, 7, 365),
            new SettingDefinition('media.max_photos', SettingType::Int, (string) MediaPolicy::MAX_PER_LISTING, 1, MediaPolicy::MAX_PER_LISTING),
            new SettingDefinition('media.max_photo_bytes', SettingType::Int, (string) MediaPolicy::MAX_BYTES, 100_000, MediaPolicy::MAX_BYTES),
            new SettingDefinition('mail.sender_address', SettingType::Email, 'no-reply@emable.example'),
            new SettingDefinition('quota.draft_write_per_hour', SettingType::Int, '20', 1, 1000),
            new SettingDefinition('quota.photo_upload_per_10_minutes', SettingType::Int, '60', 1, 1000),
            new SettingDefinition('quota.owner_lifecycle_per_hour', SettingType::Int, '30', 1, 1000),
            new SettingDefinition('audit.retention_days', SettingType::Int, '730', 90, 3650),
        ];
    }
}
