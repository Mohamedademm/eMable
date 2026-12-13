<?php

declare(strict_types=1);

namespace App\Admin\Settings\Application;

use App\Shared\Domain\DomainError;

final class SettingError extends DomainError
{
    public static function unknownKey(string $key): self
    {
        return new self('admin.settings.error.unknown_key', \sprintf('Unknown setting "%s".', $key));
    }

    public static function invalidValue(string $key): self
    {
        return new self('admin.settings.error.invalid_value', \sprintf('Invalid value for setting "%s".', $key));
    }

    public static function outOfRange(string $key, ?int $min, ?int $max): self
    {
        return new self('admin.settings.error.out_of_range', \sprintf('Value of setting "%s" out of range.', $key), [
            'min' => $min ?? 0,
            'max' => $max ?? 0,
        ]);
    }
}
