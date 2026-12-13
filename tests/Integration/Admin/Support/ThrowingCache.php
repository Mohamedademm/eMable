<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Support;

use Symfony\Contracts\Cache\CacheInterface;

/**
 * Cache dont la lecture echoue avec une exception qui n'est PAS une DbalException (panne de cache, hydratation...).
 */
final class ThrowingCache implements CacheInterface
{
    /**
     * @param array<string, mixed>|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        throw new \RuntimeException('cache backend unavailable (test)');
    }

    public function delete(string $key): bool
    {
        return true;
    }
}
