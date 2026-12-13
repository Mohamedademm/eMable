<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

/**
 * Resultat de l'analyse d'un fichier de delegations : lignes valides (avec leur effet), erreurs par ligne et comptes.
 * `errors` est borne (MAX_ERRORS) pour ne pas gonfler la base ; `errorCount` compte TOUTES les erreurs.
 */
final readonly class DelegationAnalysis
{
    public const MAX_ERRORS = 200;

    /**
     * @param list<array{line: int, region: string, code: string, fr: string, ar: string, en: string, effect: string}> $rows   lignes valides
     * @param list<array{line: int, field: ?string, code: string, value: ?string}>                                     $errors erreurs gardees (au plus MAX_ERRORS)
     */
    public function __construct(
        public array $rows,
        public array $errors,
        public int $totalRows,
        public int $errorCount,
        public int $new,
        public int $updated,
        public int $unchanged,
    ) {
    }

    public function isValid(): bool
    {
        return 0 === $this->errorCount && $this->totalRows > 0;
    }
}
