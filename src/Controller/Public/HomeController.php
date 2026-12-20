<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Controller\Public\Support\PublicHtml;
use App\Identity\Application\OrganizationProfileReader;
use App\Search\Application\ListingSearch;
use App\Search\Application\PublicListingQuery;
use App\Search\Domain\SearchCriteria;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accueil (L4-k) : recherche principale Acheter/Louer REELLE (formulaire GET vers le catalogue), types de biens et villes qui ont des annonces
 * disponibles, annonces recentes (PublicListingQuery), agences au profil active. La route `app_home` du Lot 0 est conservee.
 * Le CMS (selections editoriales, blog, FAQ) est hors perimetre (L3-q).
 */
final class HomeController extends AbstractController
{
    private const LATEST = 8;
    private const CITIES = 12;
    private const AGENCIES = 6;

    public function __construct(
        private readonly PublicListingQuery $listings,
        private readonly ListingSearch $search,
        private readonly OrganizationProfileReader $agencies,
    ) {
    }

    #[Route('/', name: 'app_root', methods: ['GET'])]
    public function root(): RedirectResponse
    {
        return $this->redirectToRoute('app_home', ['_locale' => 'fr']);
    }

    #[Route('/{_locale}', name: 'app_home', requirements: ['_locale' => CatalogController::LOCALES], methods: ['GET'])]
    public function index(Request $request): Response
    {
        $locale = $request->getLocale();
        // Onglet Acheter / Louer pre-selectionne par les liens de la navigation (?transaction=rent) ; toute autre valeur = Acheter.
        $transaction = 'rent' === $request->query->get('transaction') ? 'rent' : 'buy';
        $options = $this->search->filterOptions(new SearchCriteria(), $locale);

        return PublicHtml::privateNoCache($this->render('home/index.html.twig', [
            'transaction' => $transaction,
            'types' => $options->types,
            'cities' => \array_slice($options->cities, 0, self::CITIES),
            'latest' => $this->listings->latest($locale, self::LATEST),
            'agencies' => $this->agencies->listEnabled(self::AGENCIES),
        ]));
    }
}
