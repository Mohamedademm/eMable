<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Search\Application\PublicListingQuery;
use App\Search\Domain\ListingReference;
use App\Search\Domain\ListingSlug;
use App\Search\Infrastructure\PublicListingUrls;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recherche par REFERENCE EXACTE (L4-d) : motif strict (EM-AAAA-NNNNNN), comparaison d'egalite, redirection 302 vers la fiche. Une reference
 * tronquee ou mal formee n'est jamais transformee en LIKE : 404. Limitee a 10 par minute et par IP (contre l'enumeration).
 *
 * Un brouillon, une annonce soumise, suspendue, supprimee, etc. donne le MEME 404 qu'une reference inconnue : on ne revele pas son existence.
 * Les annonces "disparues" (vendue, expiree...) sont redirigees vers la fiche, qui repond 410 comme pour tout visiteur.
 */
final class ReferenceRedirectController extends AbstractController
{
    public function __construct(
        private readonly PublicListingQuery $listings,
        private readonly PublicListingUrls $urls,
        private readonly SearchRateLimiter $limiter,
    ) {
    }

    #[Route('/{_locale}/listings/ref/{reference}', name: 'public_reference_lookup', requirements: ['_locale' => CatalogController::LOCALES, 'reference' => '[^/]{1,40}'], methods: ['GET'])]
    public function lookup(Request $request, string $reference): RedirectResponse
    {
        $this->limiter->consume(SearchQuota::Reference, $request);

        $normalized = ListingReference::normalize($reference);
        if (null === $normalized || null === $this->listings->visibility($normalized)) {
            throw new NotFoundHttpException();
        }

        // Le slug n'est pas connu sans lire le titre : la reference seule suffit, la fiche redirige (301) vers son URL canonique.
        $response = new RedirectResponse($this->urls->listing($request->getLocale(), ListingSlug::urlKey($normalized, '')));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
