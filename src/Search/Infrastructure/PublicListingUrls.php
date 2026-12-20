<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * URL de la fiche d'une annonce. CONTRAT avec la tache 4.B : route `public_listing_show`, chemin `/{_locale}/listings/{key}`, `key` = cle d'URL
 * ("EM-2026-000001" ou "EM-2026-000001-bel-appartement"). Tant que cette route n'existe pas, le meme chemin est fabrique a partir de celui du
 * catalogue : les liens sont donc corrects avant et apres la livraison de 4.B.
 */
final class PublicListingUrls
{
    public const ROUTE = 'public_listing_show';

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function listing(string $locale, string $urlKey): string
    {
        try {
            return $this->urls->generate(self::ROUTE, ['_locale' => $locale, 'key' => $urlKey]);
        } catch (RouteNotFoundException) {
            return $this->urls->generate('public_catalog', ['_locale' => $locale]).'/'.rawurlencode($urlKey);
        }
    }
}
