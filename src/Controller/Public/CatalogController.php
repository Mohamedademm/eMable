<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Search\Application\ListingSearch;
use App\Search\Domain\SearchCriteriaParser;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Catalogue public (cahier §4.1/§4.2) : annonces disponibles, filtres cumulables, tri, pagination bornee. Le formulaire fonctionne SANS
 * JavaScript (GET). Toute lecture passe par ListingSearch (predicat unique "publiee ET non expiree") et par des DTO : aucune entite Doctrine
 * n'atteint Twig.
 *
 * - une reference valide (`ref`) mene a la recherche par reference exacte (ReferenceRedirectController, limitee) ;
 * - page au-dela de 40 = 404 (anti-aspiration) ; parametre inconnu ou hors bornes = ignore (jamais une erreur) ;
 * - 429 + Retry-After au-dela des quotas par IP (catalogue 60/min, recherche texte 20/min).
 * Cache : jamais de cache partage (le nonce CSP est propre a la requete) ; `private, no-cache`. Aucun cookie n'est pose.
 */
final class CatalogController extends AbstractController
{
    public const LOCALES = 'fr|ar|en';

    public function __construct(
        private readonly SearchCriteriaParser $parser,
        private readonly ListingSearch $search,
        private readonly SearchRateLimiter $limiter,
    ) {
    }

    #[Route('/{_locale}/listings', name: 'public_catalog', requirements: ['_locale' => self::LOCALES], methods: ['GET'])]
    public function index(Request $request): Response
    {
        $locale = $request->getLocale();
        $criteria = $this->parser->parse($request->query->all());

        if ($criteria->pageIsBeyondTheCap()) {
            throw new NotFoundHttpException();
        }
        if (null !== $criteria->reference) {
            return $this->redirectToRoute('public_reference_lookup', ['_locale' => $locale, 'reference' => $criteria->reference]);
        }

        $this->limiter->consume(SearchQuota::Catalog, $request);
        if ($criteria->hasQuery()) {
            $this->limiter->consume(SearchQuota::Text, $request);
        }

        $result = $this->search->search($criteria, $locale);

        $response = $this->render('public/catalog/index.html.twig', [
            'criteria' => $criteria,
            'result' => $result,
            'options' => $this->search->filterOptions($criteria, $locale),
        ]);
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }

    /** Autocompletion des lieux (SHOULD) : JSON borne a 8 elements, saisie echappee, limitee par IP. */
    #[Route('/{_locale}/search/suggest', name: 'public_search_suggest', requirements: ['_locale' => self::LOCALES], methods: ['GET'])]
    public function suggest(Request $request): JsonResponse
    {
        $this->limiter->consume(SearchQuota::Suggest, $request);

        // all() : un tableau a la place d'un texte (term[]=...) est simplement ignore, jamais une erreur 400.
        $term = $request->query->all()['term'] ?? null;
        $items = [];
        foreach (\is_string($term) ? $this->search->suggest($term, $request->getLocale(), 8) : [] as $suggestion) {
            $items[] = [
                'kind' => $suggestion->kind,
                'code' => $suggestion->code,
                'label' => $suggestion->label,
                'context' => $suggestion->context,
                'city' => $suggestion->cityCode,
            ];
        }

        $response = new JsonResponse(['items' => $items]);
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }
}
