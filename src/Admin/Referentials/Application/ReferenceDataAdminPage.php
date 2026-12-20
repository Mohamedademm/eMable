<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

/**
 * Une page de lignes de referentiel. Chaque ligne : id, code, name (fr/ar/en), active, sortOrder, category, parentCode,
 * parentName (fr/ar/en), properties (biens qui le referencent), listings (annonces PUBLIEES et non expirees concernees).
 */
final readonly class ReferenceDataAdminPage
{
    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $pages,
    ) {
    }
}
