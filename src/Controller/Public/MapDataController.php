<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Property\Ui\Twig\ListingExtension;
use App\Search\Application\MapPoints;
use App\Search\Domain\PublicLocation;
use App\Search\Domain\SearchCriteriaParser;
use App\Search\Infrastructure\PublicListingUrls;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Donnees de la carte publique (L4-g) : GET /{locale}/listings/map.json, memes filtres que le catalogue, rectangle (bbox) OBLIGATOIRE.
 *
 * - Contrat : {"items":[{"ref","lat","lng","title","price","url"}],"count","truncated","limit","radius","message"} ; 500 points au plus
 *   (au-dela `truncated` est vrai) ; AUCUN contact, AUCUNE adresse, AUCUNE coordonnee exacte : lat/lng sont deja degradees a 0,01 degre par le DTO.
 * - Rectangle absent, non numerique, hors bornes, inverse, vide ou trop etendu => 400 JSON propre {"error":"invalid_bbox"} (jamais une page HTML).
 * - 30 requetes par minute et par IP (429 + Retry-After). Le quota est consomme AVANT tout travail : un refus ne touche pas la base.
 * - Annonces disponibles uniquement (predicat unique "publiee ET non expiree" de src/Search). Jamais de cache partage, jamais de cookie.
 */
final class MapDataController extends AbstractController
{
    public function __construct(
        private readonly SearchCriteriaParser $parser,
        private readonly MapPoints $points,
        private readonly SearchRateLimiter $limiter,
        private readonly PublicListingUrls $listingUrls,
        private readonly ListingExtension $prices,
        private readonly TranslatorInterface $translator,
    ) {
    }

    // Priorite : ce chemin fixe l'emporte sur toute route a parametre sous /{locale}/listings/ (fiche de la tache 4.B).
    #[Route('/{_locale}/listings/map.json', name: 'public_map_data', requirements: ['_locale' => CatalogController::LOCALES], methods: ['GET'], priority: 10)]
    public function __invoke(Request $request): JsonResponse
    {
        $this->limiter->consume(SearchQuota::Map, $request);

        $query = $request->query->all();
        $criteria = $this->parser->parse($query);
        // Le parseur ignore un rectangle invalide ; pour la carte il est OBLIGATOIRE : absent ou invalide => 400.
        if (null === $criteria->bbox) {
            return new JsonResponse(['error' => 'invalid_bbox'], 400, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        $locale = $request->getLocale();
        $result = $this->points->within($criteria);

        $items = [];
        foreach ($result->points as $point) {
            $items[] = [
                'ref' => $point->reference,
                'lat' => $point->location->latitude,
                'lng' => $point->location->longitude,
                'title' => $point->title,
                'price' => $this->prices->price($point->price),
                'url' => $this->listingUrls->listing($locale, $point->urlKey),
            ];
        }

        $count = \count($items);
        $response = new JsonResponse([
            'items' => $items,
            'count' => $count,
            'truncated' => $result->truncated,
            'limit' => $result->limit,
            'radius' => PublicLocation::AREA_RADIUS_METERS,
            // Texte deja traduit (pluriel ICU de la langue de la page) : le JavaScript l'affiche tel quel avec textContent.
            'message' => $result->truncated
                ? $this->translator->trans('public.map.truncated', ['count' => $result->limit])
                : $this->translator->trans('public.map.count', ['count' => $count]),
        ]);
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
