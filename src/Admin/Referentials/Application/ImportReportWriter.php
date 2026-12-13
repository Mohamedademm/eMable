<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Admin\Referentials\Domain\ImportError;
use App\Admin\Referentials\Domain\UntrustedText;

/**
 * Rapport d'erreurs d'un lot au format CSV (UTF-8 avec BOM pour les tableurs). TOUTE cellule texte passe par
 * CsvCell::safe() : une valeur du fichier d'origine comme `=cmd|' /C calc'!A0` sort en texte inerte (L3-h).
 */
#[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
final class ImportReportWriter
{
    public const HEADER = ['line', 'field', 'error', 'value'];

    public const TRUNCATED_CODE = 'report.truncated';

    /**
     * @param iterable<ImportError> $errors      erreurs conservees (au plus DelegationAnalysis::MAX_ERRORS par lot)
     * @param int|null              $totalErrors nombre TOTAL d'erreurs du lot : s'il depasse les lignes ecrites, une derniere
     *                                           ligne `report.truncated` (ecrites/total) le dit au lecteur du fichier
     */
    public function write(iterable $errors, ?int $totalErrors = null): string
    {
        $handle = fopen('php://temp', 'w+b');
        if (false === $handle) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }
        fputcsv($handle, self::HEADER, ',', '"', '');
        $written = 0;
        foreach ($errors as $error) {
            fputcsv($handle, [
                (string) $error->getLineNumber(),
                CsvCell::safe(UntrustedText::clean($error->getField() ?? '')),
                CsvCell::safe(UntrustedText::clean($error->getErrorCode())),
                CsvCell::safe(UntrustedText::clean($error->getValue() ?? '')),
            ], ',', '"', '');
            ++$written;
        }
        if (null !== $totalErrors && $totalErrors > $written) {
            fputcsv($handle, ['0', '', self::TRUNCATED_CODE, \sprintf('%d/%d', $written, $totalErrors)], ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }
}
