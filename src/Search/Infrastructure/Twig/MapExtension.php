<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Twig;

use App\Search\Domain\BoundingBox;
use App\Search\Domain\MapResult;
use App\Search\Domain\PublicLocation;
use App\Search\Domain\SearchCriteria;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Configuration de la carte publique pour le gabarit (templates/public/_map) : public_map_config(criteria, locale).
 * Tout vient du serveur (URL, filtres, rectangle, parametres) : le JavaScript ne construit rien a partir de la saisie.
 * Les filtres transmis sont ceux du catalogue SANS tri, page, vue ni rectangle (le rectangle est celui de la carte).
 */
final class MapExtension extends AbstractExtension
{
    /** Parametres du catalogue qui ne sont PAS des filtres de la carte. */
    private const NOT_FILTERS = ['bbox', 'page', 'per_page', 'sort', 'view', 'ref'];

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%app.map.tiles_url%')]
        private readonly string $tilesUrl,
        #[Autowire('%app.map.bounds%')]
        private readonly string $defaultBounds,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('public_map_config', $this->config(...))];
    }

    /**
     * @return array<string, mixed>
     */
    public function config(SearchCriteria $criteria, string $locale): array
    {
        $default = BoundingBox::tryParse($this->defaultBounds) ?? throw new \LogicException('Invalid parameter app.map.bounds.');
        $filters = array_diff_key($criteria->canonicalQuery(), array_flip(self::NOT_FILTERS));

        return [
            'url' => $this->urls->generate('public_map_data', ['_locale' => $locale]),
            'listUrl' => $this->urls->generate('public_catalog', ['_locale' => $locale]),
            // Objet JSON ({}), jamais une liste vide ([]) : le JavaScript lit des paires nom/valeur.
            'filters' => [] === $filters ? new \stdClass() : $filters,
            'bounds' => self::bounds($criteria->bbox ?? $default),
            'defaultBounds' => self::bounds($default),
            // Tuiles : uniquement un modele HTTPS explicite ; sinon rien (aucune tuile tierce, L4-h).
            'tilesUrl' => str_starts_with($this->tilesUrl, 'https://') ? $this->tilesUrl : '',
            'maxPoints' => MapResult::MAX_POINTS,
            'radius' => PublicLocation::AREA_RADIUS_METERS,
        ];
    }

    /**
     * @return list<float>
     */
    private static function bounds(BoundingBox $box): array
    {
        return [$box->west, $box->south, $box->east, $box->north];
    }
}
