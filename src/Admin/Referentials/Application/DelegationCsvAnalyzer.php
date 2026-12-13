<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Admin\Referentials\Domain\ImportError;
use App\Admin\Referentials\Domain\UntrustedText;

/**
 * Analyse d'un fichier CSV de delegations (villes d'un gouvernorat, L3-h) : AUCUNE ecriture, AUCUN acces base (les
 * gouvernorats et villes connus sont fournis). Format FIXE, UTF-8, separateur virgule, une delegation par ligne :
 *
 *     region_code,city_code,name_fr,name_ar,name_en
 *
 * Le numero de ligne est celui de la ligne PHYSIQUE (l'en-tete est la ligne 1). Une cellule ne contient jamais de saut de
 * ligne : un champ multi-ligne est refuse. Les erreurs sont rapportees ligne par ligne ; une seule erreur rend le fichier
 * non confirmable (tout ou rien).
 */
final class DelegationCsvAnalyzer
{
    public const HEADER = ['region_code', 'city_code', 'name_fr', 'name_ar', 'name_en'];
    public const MAX_ROWS = 5000;
    public const MAX_LINE_BYTES = 1500;
    public const NAME_MAX = 160;
    public const CODE_MAX = 80;

    private const CODE_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D';
    private const REGION_PATTERN = '/\A[A-Z0-9]{2,3}(?:-[A-Z0-9]{1,6})?\z/D';
    private const FORBIDDEN_CHARS = '~[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u';
    /**
     * Un nom qui commence (apres espaces, espaces insecables, caracteres de format invisibles) par = + - @ ou leur forme
     * pleine chasse serait interprete comme une FORMULE par un tableur qui rouvre un export : refuse des l'analyse.
     */
    private const FORMULA_PREFIX = '~\A[\s\p{Z}\p{Cf}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]~u';

    /**
     * @param array<string, true>                                                      $regionCodes    gouvernorats connus (code => true)
     * @param array<string, array{region: string, fr: string, ar: string, en: string}> $existingCities villes deja en base (code => donnees)
     * @param array<string, string>                                                    $idCollisions   code du fichier => code de la ville D'UN AUTRE code qui occupe deja son
     *                                                                                                 identifiant deterministe (l'ecriture violerait la cle primaire)
     */
    public function analyze(string $content, array $regionCodes, array $existingCities, array $idCollisions = []): DelegationAnalysis
    {
        $errors = [];
        $errorCount = 0;
        $add = static function (int $line, ?string $field, string $code, ?string $value = null) use (&$errors, &$errorCount): void {
            ++$errorCount;
            if (\count($errors) < DelegationAnalysis::MAX_ERRORS) {
                // La valeur fautive est un extrait BRUT d'un fichier non fiable : controles et bidi retires des maintenant.
                $errors[] = ['line' => $line, 'field' => $field, 'code' => $code, 'value' => null === $value ? null : mb_substr(UntrustedText::clean($value), 0, ImportError::VALUE_MAX)];
            }
        };

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (str_contains($content, "\0")) {
            $add(0, null, 'file.binary');

            return new DelegationAnalysis([], $errors, 0, $errorCount, 0, 0, 0);
        }

        $lines = explode("\n", $content);
        if ('' === end($lines)) {
            array_pop($lines); // saut de ligne final
        }
        $headerLine = array_shift($lines);
        if (null === $headerLine || self::HEADER !== self::cells(rtrim($headerLine, "\r"), true)) {
            $add(1, null, 'file.header_mismatch', null !== $headerLine && mb_check_encoding($headerLine, 'UTF-8') ? mb_substr(rtrim($headerLine, "\r"), 0, 200) : null);

            return new DelegationAnalysis([], $errors, 0, $errorCount, 0, 0, 0);
        }
        if (\count($lines) > self::MAX_ROWS) {
            $add(self::MAX_ROWS + 2, null, 'file.too_many_rows');

            return new DelegationAnalysis([], $errors, \count($lines), $errorCount, 0, 0, 0);
        }

        $rows = [];
        $seen = [];
        $new = $updated = $unchanged = 0;
        foreach ($lines as $index => $raw) {
            $line = $index + 2;
            $raw = rtrim($raw, "\r");
            if (\strlen($raw) > self::MAX_LINE_BYTES) {
                $add($line, null, 'row.line_too_long');
                continue;
            }
            if (!mb_check_encoding($raw, 'UTF-8')) {
                $add($line, null, 'row.invalid_encoding');
                continue;
            }
            if ('' === trim($raw)) {
                $add($line, null, 'row.blank_line');
                continue;
            }

            $cells = self::cells($raw, false);
            if (\count($cells) !== \count(self::HEADER)) {
                $add($line, null, 'row.column_count', mb_substr($raw, 0, 200));
                continue;
            }
            [$region, $code, $fr, $ar, $en] = $cells;

            $valid = true;
            foreach (array_combine(self::HEADER, $cells) as $field => $value) {
                if (1 === preg_match(self::FORBIDDEN_CHARS, $value)) {
                    $add($line, $field, 'row.invalid_characters', $value);
                    $valid = false;
                }
            }
            if (!$valid) {
                continue;
            }

            if (1 !== preg_match(self::REGION_PATTERN, $region)) {
                $add($line, 'region_code', 'row.invalid_code', $region);
                $valid = false;
            } elseif (!isset($regionCodes[$region])) {
                $add($line, 'region_code', 'row.unknown_region', $region);
                $valid = false;
            }
            if (1 !== preg_match(self::CODE_PATTERN, $code) || \strlen($code) > self::CODE_MAX) {
                $add($line, 'city_code', 'row.invalid_code', $code);
                $valid = false;
            } elseif (isset($seen[$code])) {
                $add($line, 'city_code', 'row.duplicate_code', $code);
                $valid = false;
            }
            foreach (['name_fr' => $fr, 'name_ar' => $ar, 'name_en' => $en] as $field => $name) {
                if ('' === $name) {
                    $add($line, $field, 'row.missing_name');
                    $valid = false;
                } elseif (1 === preg_match(self::FORMULA_PREFIX, $name)) {
                    $add($line, $field, 'row.formula_prefix', $name);
                    $valid = false;
                } elseif (mb_strlen($name) > self::NAME_MAX) {
                    $add($line, $field, 'row.name_too_long', $name);
                    $valid = false;
                }
            }
            if (!$valid) {
                continue;
            }
            $seen[$code] = true;

            $existing = $existingCities[$code] ?? null;
            if (null !== $existing && $existing['region'] !== $region) {
                $add($line, 'region_code', 'row.region_mismatch', $region);
                continue;
            }
            if (isset($idCollisions[$code])) {
                // L'identifiant deterministe de ce code est deja pris par une ville d'un AUTRE code : refuse ici, jamais un 500 a l'ecriture.
                $add($line, 'city_code', 'row.id_collision', $code);
                continue;
            }
            $effect = match (true) {
                null === $existing => 'new',
                $existing['fr'] === $fr && $existing['ar'] === $ar && $existing['en'] === $en => 'unchanged',
                default => 'updated',
            };
            match ($effect) {
                'new' => ++$new,
                'updated' => ++$updated,
                default => ++$unchanged,
            };
            $rows[] = ['line' => $line, 'region' => $region, 'code' => $code, 'fr' => $fr, 'ar' => $ar, 'en' => $en, 'effect' => $effect];
        }

        if ([] === $lines) {
            $add(2, null, 'file.no_rows');
        }

        return new DelegationAnalysis($rows, $errors, \count($lines), $errorCount, $new, $updated, $unchanged);
    }

    /**
     * @return list<string> cellules nettoyees (espaces de bord retires)
     */
    private static function cells(string $line, bool $lowercase): array
    {
        $cells = array_map(static fn (?string $cell): string => trim((string) $cell), str_getcsv($line, ',', '"', ''));

        return $lowercase ? array_map(mb_strtolower(...), $cells) : $cells;
    }
}
