<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Controller\Public\Support\PublicHtml;
use App\Search\Application\CityStats;
use App\Search\Application\ListingSearch;
use App\Search\Domain\SearchCriteriaParser;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages ville (`/cities/{code}`) et ville + type (`/cities/{code}/{type}`), L4-j : contenu = DONNEES REELLES (decompte, fourchette de prix, annonces),
 * jamais de texte genere (cahier §12). Code de ville inconnu ou type inconnu/inactif = 404. Une ville (ou un couple ville + type) sans annonce
 * disponible reste une page valide mais `noindex`, avec un message vide utile.
 */
final class CityController extends AbstractController
{
    private const CODE = '[a-z0-9]+(?:[-_][a-z0-9]+)*';
    private const LISTING_COUNT = 12;

    public function __construct(
        private readonly CityStats $stats,
        private readonly ListingSearch $search,
        private readonly SearchCriteriaParser $parser,
        private readonly SearchRateLimiter $limiter,
    ) {
    }

    #[Route('/{_locale}/cities/{code}', name: 'public_city_show', requirements: ['_locale' => CatalogController::LOCALES, 'code' => self::CODE], methods: ['GET'])]
    #[Route('/{_locale}/cities/{code}/{type}', name: 'public_city_type_show', requirements: ['_locale' => CatalogController::LOCALES, 'code' => self::CODE, 'type' => self::CODE], methods: ['GET'])]
    public function show(Request $request, string $code, ?string $type = null): Response
    {
        $this->limiter->consume(SearchQuota::Catalog, $request);
        $locale = $request->getLocale();

        // Le parseur ne retient que des codes bien formes ; l'existence de la ville et du type est verifiee ci-dessous.
        $criteria = $this->parser->parse(array_filter(['city' => $code, 'type' => $type, 'per_page' => (string) self::LISTING_COUNT], static fn (?string $value): bool => null !== $value));
        $statistics = $this->stats->forCity($code, $type, $locale);
        if (null === $statistics) {
            throw new NotFoundHttpException();
        }

        $options = $this->search->filterOptions($criteria, $locale);
        $typeName = null;
        if (null !== $type) {
            foreach ($options->types as $option) {
                if ($option->code === $type) {
                    $typeName = $option->label;
                }
            }
            if (null === $typeName) {
                throw new NotFoundHttpException();
            }
        }

        $result = $this->search->search($criteria, $locale);

        return PublicHtml::privateNoCache($this->render('public/city/show.html.twig', [
            'city' => $statistics,
            'type' => $type,
            'typeName' => $typeName,
            'types' => $options->types,
            'criteria' => $criteria,
            'result' => $result,
            'indexable' => $statistics->publishedCount > 0,
        ]));
    }
}
