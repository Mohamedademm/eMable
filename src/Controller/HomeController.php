<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    /** Langues publiques (D6) : la premiere est la langue par defaut. */
    public const LOCALES = 'fr|ar|en';

    #[Route('/', name: 'app_root', methods: ['GET'])]
    public function root(): RedirectResponse
    {
        return $this->redirectToRoute('app_home', ['_locale' => 'fr']);
    }

    #[Route('/{_locale}', name: 'app_home', requirements: ['_locale' => self::LOCALES], methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Coquille : le formulaire n'effectue pas encore de recherche ; on ne fait que
        // pre-selectionner l'onglet Acheter / Louer a partir d'une valeur connue.
        $transaction = 'rent' === $request->query->get('transaction') ? 'rent' : 'buy';

        return $this->render('home/index.html.twig', [
            'transaction' => $transaction,
        ]);
    }
}
