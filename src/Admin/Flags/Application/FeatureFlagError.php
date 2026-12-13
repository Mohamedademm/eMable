<?php

declare(strict_types=1);

namespace App\Admin\Flags\Application;

use App\Shared\Domain\DomainError;

final class FeatureFlagError extends DomainError
{
    public static function unknownKey(string $key): self
    {
        return new self('admin.flags.error.unknown_key', \sprintf('Unknown feature flag "%s".', $key));
    }

    public static function invalidScope(): self
    {
        return new self('admin.flags.error.invalid_scope', 'Invalid flag scope.');
    }
}
