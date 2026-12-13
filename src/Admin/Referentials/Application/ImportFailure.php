<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Shared\Domain\DomainError;

/**
 * Refus d'une operation sur un lot d'import (etat, quota, lot perime). Le code est une cle de traduction.
 */
final class ImportFailure extends DomainError
{
    public static function notConfirmable(): self
    {
        return new self('admin.referentials.error.not_confirmable', 'The batch is not awaiting confirmation.');
    }

    public static function stale(): self
    {
        return new self('admin.referentials.error.stale', 'Reference data changed since the preview; upload the file again.');
    }

    public static function quotaExceeded(int $retryAfter): self
    {
        return new self('admin.referentials.error.quota', 'Too many imports.', ['retryAfter' => $retryAfter]);
    }

    public function retryAfter(): int
    {
        $value = $this->getParameters()['retryAfter'] ?? 60;

        return max(1, (int) $value);
    }
}
