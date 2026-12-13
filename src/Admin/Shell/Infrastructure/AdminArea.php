<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reconnaissance du back-office. Volontairement LARGE (echec ferme) : le chemin est decode (`/fr/%61dmin` atteint la
 * meme route que `/fr/admin`) et le nom de route / la classe du controleur comptent aussi.
 */
final class AdminArea
{
    /** Espace `/admin` nu (sonde de test du Lot 1 comprise) ou `/{locale}/admin`. */
    private const PATH = '#^/+(?:(?:fr|ar|en)/+)?admin(?:/|$)#i';

    /** Routes REELLES du back-office : `/{locale}/admin` uniquement (la sonde de test `/admin/_probe` est exclue). */
    private const LOCALIZED_PATH = '#^/+(?:fr|ar|en)/+admin(?:/|$)#i';

    public const ROUTE_PREFIX = 'admin_';
    public const CONTROLLER_NAMESPACE = 'App\\Admin\\';

    public static function isAdminPath(Request $request): bool
    {
        return 1 === preg_match(self::PATH, rawurldecode($request->getPathInfo()));
    }

    /**
     * Route du back-office : chemin localise, nom `admin_*` ou controleur du namespace App\Admin.
     */
    public static function isAdminRoute(Request $request, ?string $controllerClass = null): bool
    {
        $route = $request->attributes->get('_route');
        $controller = $request->attributes->get('_controller');

        return 1 === preg_match(self::LOCALIZED_PATH, rawurldecode($request->getPathInfo()))
            || (\is_string($route) && str_starts_with($route, self::ROUTE_PREFIX))
            || (null !== $controllerClass && str_starts_with($controllerClass, self::CONTROLLER_NAMESPACE))
            || (\is_string($controller) && str_starts_with($controller, self::CONTROLLER_NAMESPACE));
    }
}
