<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Property\Domain\PropertyCategory;

/**
 * Les cinq referentiels administrables (L4, tache 4.0) et ce qui les distingue : table, famille d'identifiant
 * deterministe (ReferenceId::for), format du code, parent (gouvernorat d'une ville, ville d'un quartier), rang d'affichage.
 *
 * Valeur de l'enum = segment d'URL (`/admin/referentials/cities`). Les noms de table et de colonne viennent de CE
 * catalogue ferme, jamais d'une saisie : ils peuvent donc etre assembles dans le SQL.
 */
enum ReferenceDataAdminKind: string
{
    case Region = 'regions';
    case City = 'cities';
    case District = 'districts';
    case Type = 'types';
    case Amenity = 'amenities';

    /** Cle de traduction / suffixe de route : `admin.referentials.kind.<singular>`, `admin_ref_<singular>_index`. */
    public function singular(): string
    {
        return match ($this) {
            self::Region => 'region',
            self::City => 'city',
            self::District => 'district',
            self::Type => 'type',
            self::Amenity => 'amenity',
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::Region => 'region',
            self::City => 'city',
            self::District => 'district',
            self::Type => 'property_type',
            self::Amenity => 'amenity',
        };
    }

    /** Famille de ReferenceId::for() (la meme que celle des chargeurs et de l'import). */
    public function idKind(): string
    {
        return $this->table();
    }

    public function codeMaxLength(): int
    {
        return match ($this) {
            self::Region => 12,
            self::City => 80,
            self::District => 100,
            self::Type, self::Amenity => 40,
        };
    }

    /** Format du code (ASCII sans espace) : un code est une cle stable, jamais un libelle. */
    public function codePattern(): string
    {
        return match ($this) {
            self::Region => '/^[A-Z]{2}-[A-Z0-9]{1,8}$/D',
            self::City, self::District => '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',
            self::Type, self::Amenity => '/^[a-z][a-z0-9_]*$/D',
        };
    }

    /** Table parente : gouvernorat d'une ville, ville d'un quartier. */
    public function parentKind(): ?self
    {
        return match ($this) {
            self::City => self::Region,
            self::District => self::City,
            default => null,
        };
    }

    public function parentColumn(): ?string
    {
        return match ($this) {
            self::City => 'region_id',
            self::District => 'city_id',
            default => null,
        };
    }

    public function hasSortOrder(): bool
    {
        return self::Type === $this || self::Amenity === $this;
    }

    public function hasCategory(): bool
    {
        return self::Type === $this;
    }

    /**
     * @return list<string>
     */
    public static function categories(): array
    {
        return array_map(static fn (PropertyCategory $category): string => $category->value, PropertyCategory::cases());
    }

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }
}
