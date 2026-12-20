<?php

declare(strict_types=1);

namespace App\Controller\Seo;

/**
 * Ce que la balise <head> d'une page publique doit porter pour le SEO (L4-l, L4-m) : une valeur calculee cote serveur, rendue par
 * templates/_seo/_head.html.twig (auto-echappement Twig pour chaque attribut ; seul le JSON-LD, deja encode par SeoJsonLd, est insere tel quel).
 * Une propriete null/vide n'est pas rendue.
 */
final readonly class SeoHead
{
    /**
     * @param list<array{hreflang: string, href: string}>                  $alternates hreflang absolus (vide pour une page non indexable)
     * @param list<array{attribute: string, key: string, content: string}> $meta       Open Graph (`property`) et Twitter (`name`)
     * @param list<string>                                                 $jsonLd     blocs JSON-LD DEJA encodes (SeoJsonLd::encode)
     */
    public function __construct(
        public ?string $robots,
        public ?string $canonical,
        public array $alternates = [],
        public array $meta = [],
        public array $jsonLd = [],
    ) {
    }
}
