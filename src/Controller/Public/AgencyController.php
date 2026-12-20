<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Controller\Public\Support\PublicHtml;
use App\Identity\Application\OrganizationProfileReader;
use App\Search\Application\AgencyListings;
use App\Search\Domain\SearchCriteria;
use App\Search\Infrastructure\SearchQuota;
use App\Search\Infrastructure\SearchRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique d'une agence (L4-j) : profil OPT-IN. Une agence dont l'administrateur n'a pas active le profil (ou qui n'existe pas) n'a PAS de
 * page : 404 identique dans les deux cas, et elle n'est jamais listee. Les annonces viennent de la porte de lecture publique (disponibles seulement).
 * Une agence sans annonce disponible garde sa page (profil publie) mais est `noindex`, avec un message vide utile.
 */
final class AgencyController extends AbstractController
{
    public function __construct(
        private readonly OrganizationProfileReader $profiles,
        private readonly AgencyListings $listings,
        private readonly SearchRateLimiter $limiter,
    ) {
    }

    #[Route('/{_locale}/agencies/{slug}', name: 'public_agency_show', requirements: ['_locale' => CatalogController::LOCALES, 'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'])]
    public function show(Request $request, string $slug): Response
    {
        $this->limiter->consume(SearchQuota::Catalog, $request);

        // all() : "page[]=1" est simplement ignore (jamais une erreur) ; non numerique ou <= 0 = page 1.
        $rawPage = $request->query->all()['page'] ?? null;
        $page = \is_string($rawPage) && 1 === preg_match('/\A\d{1,6}\z/D', $rawPage) ? max(1, (int) $rawPage) : 1;
        if ($page > SearchCriteria::MAX_PAGE) {
            throw new NotFoundHttpException();
        }

        $profile = $this->profiles->findEnabledBySlug($slug);
        $organizationId = null === $profile ? null : $this->profiles->findEnabledIdBySlug($slug);
        if (null === $profile || null === $organizationId) {
            throw new NotFoundHttpException();
        }

        $result = $this->listings->page($organizationId, $request->getLocale(), $page);

        return PublicHtml::privateNoCache($this->render('public/agency/show.html.twig', [
            'agency' => $profile,
            'result' => $result,
            'indexable' => !$result->isEmpty() && 1 === $page,
        ]));
    }
}
