<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Support;

use Psr\Log\AbstractLogger;

/**
 * Journal de test : conserve les messages pour verifier qu'un echec n'est jamais silencieux.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }

    public function countAt(string $level): int
    {
        return \count(array_filter($this->records, static fn (array $r): bool => $r['level'] === $level));
    }
}
