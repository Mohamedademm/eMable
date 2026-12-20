<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Twig;

use App\Search\Domain\PublicCard;
use App\Search\Domain\SearchCriteria;
use App\Search\Infrastructure\PublicListingUrls;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonctions Twig du catalogue public :
 *  - public_listing_path(card|urlKey) : lien vers la fiche ;
 *  - catalog_path(criteria, changes) : URL du catalogue pour ces criteres (parametres canoniques, tries), avec des modifications nommees
 *    (ex. {page: 2}) ; `null` retire un parametre.
 */
final class SearchExtension extends AbstractExtension
{
    public function __construct(
        private readonly PublicListingUrls $listingUrls,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_listing_path', $this->listingPath(...)),
            new TwigFunction('catalog_path', $this->catalogPath(...)),
        ];
    }

    public function listingPath(PublicCard|string $card, string $locale): string
    {
        return $this->listingUrls->listing($locale, $card instanceof PublicCard ? $card->urlKey : $card);
    }

    /**
     * @param array<string, mixed> $changes arguments nommes de SearchCriteria a modifier (ex. ['page' => 2]) ; la page repart a 1 si un filtre change
     */
    public function catalogPath(SearchCriteria $criteria, string $locale, array $changes = []): string
    {
        $changed = $criteria->with($changes);
        if (!\array_key_exists('page', $changes)) {
            $changed = $changed->with(['page' => 1]);
        }

        return $this->urls->generate('public_catalog', ['_locale' => $locale] + $changed->canonicalQuery());
    }
}
