<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StyleguideController extends AbstractController
{
    /** Statuts d'annonce presentes dans le guide (cycle de moderation du cahier). */
    private const LISTING_STATUSES = ['draft', 'pending', 'published', 'rejected', 'closed', 'archived'];

    #[Route('/{_locale}/styleguide', name: 'app_styleguide', requirements: ['_locale' => HomeController::LOCALES], methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('styleguide/index.html.twig', [
            'statuses' => self::LISTING_STATUSES,
        ]);
    }
}
