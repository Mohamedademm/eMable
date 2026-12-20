<?php

declare(strict_types=1);

namespace App\Search\Application;

/**
 * Une page publique INDEXABLE du sitemap, decrite par ses elements (jamais par une URL : c'est le routeur, cote controleur, qui la fabrique, comme pour
 * la balise canonique ; les deux ne peuvent donc pas diverger). `lastModified` = `updated_at` REEL de l'annonce (ou le plus recent des annonces
 * de la page) ; null quand aucune date fiable n'existe (la balise `lastmod` est alors omise, jamais inventee).
 */
final readonly class SitemapEntry
{
    /** Catalogue d'une operation : `key` = "buy" | "rent". */
    public const CATALOG_OPERATION = 'catalog_operation';
    /** Catalogue d'une operation et d'un type : `key` = "buy" | "rent", `second` = code du type. */
    public const CATALOG_TYPE = 'catalog_type';
    /** Page ville : `key` = code de la ville. */
    public const CITY = 'city';
    /** Page ville + type : `key` = code de la ville, `second` = code du type. */
    public const CITY_TYPE = 'city_type';
    /** Page agence : `key` = slug. */
    public const AGENCY = 'agency';
    /** Fiche : `key` = cle d'URL (reference + slug). */
    public const LISTING = 'listing';

    public function __construct(
        public string $kind,
        public string $key,
        public ?string $second = null,
        public ?\DateTimeImmutable $lastModified = null,
    ) {
    }
}
