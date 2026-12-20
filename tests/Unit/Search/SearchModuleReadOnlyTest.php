<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use PHPUnit\Framework\TestCase;

/**
 * Le module Search LIT Property, ne l'ecrit jamais (L4-a). La frontiere de dependances est verifiee par deptrac (`Search: [Shared, Property]`) ;
 * ce test verifie en plus qu'aucune ecriture n'existe dans src/Search/** : ni persist/flush/remove de l'ORM, ni INSERT/UPDATE/DELETE en SQL,
 * ni transaction. (L'unique ecriture du module, la ligne d'audit agregee d'un 429, est dans SearchRateLimiter et est la seule exception nommee.).
 */
final class SearchModuleReadOnlyTest extends TestCase
{
    private const ALLOWED_WRITER = 'SearchRateLimiter.php';

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $root = \dirname(__DIR__, 3).'/src/Search';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function testSearchModuleNeverWrites(): void
    {
        $files = $this->files();
        self::assertGreaterThan(10, \count($files));

        $violations = [];
        foreach ($files as $file) {
            $lines = file($file) ?: [];
            foreach ($lines as $number => $line) {
                $code = trim($line);
                if ('' === $code || str_starts_with($code, '*') || str_starts_with($code, '//') || str_starts_with($code, '/*')) {
                    continue;
                }
                $isWrite = 1 === preg_match('/->\s*(persist|flush|remove|merge|refresh|detach|wrapInTransaction|transactional|beginTransaction|commit|rollBack|executeStatement|executeUpdate)\s*\(|[cC]onnection\s*->\s*(insert|update|delete)\s*\(|[eE]ntityManager\s*->\s*clear\s*\(/', $code)
                    || 1 === preg_match('/\b(INSERT\s+INTO|UPDATE\s+[a-z_]+\s+SET|DELETE\s+FROM|TRUNCATE|DROP\s+TABLE|ALTER\s+TABLE|CREATE\s+TABLE)\b/i', $code);
                if ($isWrite && self::ALLOWED_WRITER !== basename($file)) {
                    $violations[] = basename($file).':'.($number + 1).' '.$code;
                }
            }
        }

        self::assertSame([], $violations, "src/Search must not write:\n".implode("\n", $violations));
    }

    public function testTheOnlyWriterIsTheAggregatedThrottleAudit(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3).'/src/Search/Infrastructure/SearchRateLimiter.php');

        self::assertSame(1, preg_match_all('/->flush\(\)/', $source));
        self::assertSame(1, preg_match_all('/->record\(/', $source));
        self::assertStringContainsString("'search.throttled'", $source);
    }

    public function testDeptracRulesAllowSearchOnlySharedAndProperty(): void
    {
        $config = (string) file_get_contents(\dirname(__DIR__, 3).'/deptrac.yaml');

        self::assertMatchesRegularExpression('/^\s+Search: \[Shared, Property\]\s*$/m', $config);
        // Aucune autre couche ne depend de Search sauf la couche Web (controleurs).
        foreach (explode("\n", $config) as $line) {
            if (1 === preg_match('/^\s+(\w+): \[(.*)\]/', $line, $m) && 'Web' !== $m[1] && 'Search' !== $m[1]) {
                self::assertStringNotContainsString('Search', $m[2], $m[1].' must not depend on Search');
            }
        }
    }

    public function testPublicSqlNeverReadsContactOrAddressColumns(): void
    {
        $sources = '';
        foreach ($this->files() as $file) {
            $sources .= file_get_contents($file);
        }

        foreach (['contact_name', 'contact_phone', 'contact_email', 'address_line', 'moderation_reason', 'duplicate_fingerprint', 'owner_id', 'password', 'app_user'] as $column) {
            self::assertStringNotContainsString($column, $sources, $column.' must never be read by the public search module');
        }
    }
}
