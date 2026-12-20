<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Shared\Domain\DomainError;

/**
 * Refus metier d'une modification de referentiel (L4, tache 4.0). Chaque refus nomme le CHAMP fautif (`code`, `name_fr`,
 * `name_ar`, `name_en`, `parent`, `category`, `sort_order`) : l'ecran reaffiche le formulaire (422) avec l'erreur au champ.
 * `notFound()` n'a pas de champ (404).
 */
final class ReferenceDataAdminError extends DomainError
{
    /**
     * @param array<string, scalar> $parameters
     */
    private function __construct(string $errorCode, private readonly ?string $field, string $message, array $parameters = [])
    {
        parent::__construct($errorCode, $message, $parameters);
    }

    public function getField(): ?string
    {
        return $this->field;
    }

    public static function notFound(): self
    {
        return new self('admin.refdata.error.not_found', null, 'Unknown reference data row.');
    }

    public static function nameRequired(string $field): self
    {
        return new self('admin.refdata.error.name_required', $field, \sprintf('The name "%s" is required.', $field));
    }

    public static function nameInvalid(string $field): self
    {
        return new self('admin.refdata.error.name_invalid', $field, \sprintf('The name "%s" is too long or contains control characters.', $field), ['max' => 160]);
    }

    public static function nameDuplicate(string $field): self
    {
        return new self('admin.refdata.error.name_duplicate', $field, \sprintf('Another row already uses this "%s".', $field));
    }

    public static function codeRequired(): self
    {
        return new self('admin.refdata.error.code_required', 'code', 'The code is required.');
    }

    public static function codeInvalid(int $max): self
    {
        return new self('admin.refdata.error.code_invalid', 'code', 'The code format is invalid.', ['max' => $max]);
    }

    public static function codeDuplicate(): self
    {
        return new self('admin.refdata.error.code_duplicate', 'code', 'This code is already used.');
    }

    public static function codeImmutable(): self
    {
        return new self('admin.refdata.error.code_immutable', 'code', 'A code cannot be changed after creation.');
    }

    public static function parentUnknown(): self
    {
        return new self('admin.refdata.error.parent_unknown', 'parent', 'The parent is unknown or inactive.');
    }

    public static function parentImmutable(): self
    {
        return new self('admin.refdata.error.parent_immutable', 'parent', 'The parent cannot be changed after creation.');
    }

    public static function categoryInvalid(): self
    {
        return new self('admin.refdata.error.category_invalid', 'category', 'Unknown category.');
    }

    public static function sortInvalid(): self
    {
        return new self('admin.refdata.error.sort_invalid', 'sort_order', 'The sort order must be an integer between 0 and 32767.', ['min' => 0, 'max' => 32767]);
    }
}
