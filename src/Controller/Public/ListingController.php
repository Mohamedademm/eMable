<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Controller\Public\Support\ListingKey;
use App\Controller\Public\Support\PublicHtml;
use App\Search\Application\AgencyListings;
use App\Search\Application\PublicListingQuery;
use App\Search\Application\SimilarListings;
use App\Search\Domain\PublicStatus;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fiche publique d'une annonce (L4-b, L4-i), via l'UNIQUE porte de lecture (PublicListingQuery) et des DTO : aucune entite Doctrine n'atteint Twig.
 *
 *  - disponible ou reservee : 200 (la reservee porte un bandeau) ;
 *  - deja publiee mais plus disponible (vendue, louee, expiree, archivee) : 410 Gone, sans prix ni photo, avec des annonces similaires ;
 *  - tout le reste (brouillon, soumise, moderation, correction, rejetee, suspendue, supprimee, annulee) et toute reference inconnue : le MEME
 *    404 (meme chemin de code, meme page) : l'existence d'une annonce non publique n'est jamais revelee ;
 *  - cle d'URL sans slug ou avec un slug obsolete : 301 vers l'URL canonique ; la cle n'est jamais reflechie telle quelle (en-tete Location
 *    fabrique par le routeur a partir de la reference et du titre de la base).
 * Vie privee (L4-c) : le DTO ne porte NI contact, NI adresse exacte, NI coordonnees precises ; le bouton « Contacter » est un etat « bientot
 * disponible » (Lot 5, Lead), jamais un mailto:/tel:.
 * Quotas par IP (L4-n) : chaque fiche consomme le quota du catalogue ; une reference non publique consomme en plus le quota « reference » (10/min).
 */
final class ListingController extends AbstractController
{
    /** Cle d'URL : commence par une reference complete (insensible a la casse) ; ne chevauche donc jamais `map.json`, `ref/...` ni `search/suggest`. */
    private const KEY = '[Ee][Mm]-[0-9]{4}-[0-9]{6}[^/]{0,180}';

    public function __construct(
        private readonly PublicListingQuery $listings,
        private readonly SimilarListings $similar,
        private readonly AgencyListings $agencies,
        private readonly SearchRateLimiter $limiter,
    ) {
    }

    #[Route('/{_locale}/listings/{key}', name: 'public_listing_show', requirements: ['_locale' => CatalogController::LOCALES, 'key' => self::KEY], methods: ['GET'])]
    public function show(Request $request, string $key): Response
    {
        $this->limiter->consume(SearchQuota::Catalog, $request);

        $locale = $request->getLocale();
        $reference = ListingKey::reference($key);
        $status = null === $reference ? null : $this->listings->visibility($reference);
        if (null === $reference || null === $status) {
            $this->limiter->consume(SearchQuota::Reference, $request);

            throw new NotFoundHttpException();
        }

        if (PublicStatus::Gone === $status) {
            $response = $this->render('public/listing/gone.html.twig', [
                'reference' => $reference,
                'similar' => $this->similar->forReference($reference, $locale, 6),
            ], new Response(status: Response::HTTP_GONE));

            return PublicHtml::privateNoCache($response);
        }

        $view = $this->listings->findByReference($reference, $locale);
        if (null === $view) {
            // Course : l'annonce a cesse d'etre visible entre les deux lectures. Meme 404 que partout.
            throw new NotFoundHttpException();
        }

        if ($key !== $view->urlKey) {
            $redirect = $this->redirectToRoute('public_listing_show', ['_locale' => $locale, 'key' => $view->urlKey], Response::HTTP_MOVED_PERMANENTLY);
            $redirect->headers->set('Cache-Control', 'private, no-cache');

            return $redirect;
        }

        $response = $this->render('public/listing/show.html.twig', [
            'listing' => $view,
            'agencySlug' => null === $view->agencyName ? null : $this->agencies->profileSlugOfListing($reference),
            'similar' => $this->similar->forReference($reference, $locale, 6),
        ]);

        return PublicHtml::privateNoCache($response);
    }
}
