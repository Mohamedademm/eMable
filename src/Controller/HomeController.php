<?php

declare(strict_types=1);

namespace App\Controller;

/**
 * Reduit a la constante des langues publiques (utilisee par StyleguideController, hors du perimetre du Lot 4.B) : les routes de l'accueil
 * (`app_root`, `app_home`) vivent desormais dans App\Controller\Public\HomeController.
 */
final class HomeController
{
    /** Langues publiques (D6) : la premiere est la langue par defaut. */
    public const LOCALES = 'fr|ar|en';

    private function __construct()
    {
    }
}
