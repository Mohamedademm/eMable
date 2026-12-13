<?php

declare(strict_types=1);

namespace App\Admin\Shell\Application;

use App\Identity\Domain\Permission;

/**
 * Entree du menu du back-office. Affichee seulement si la permission est accordee ET si la route existe ;
 * le menu n'est qu'un confort : l'acces reel est refuse par AdminPermissionGuard.
 */
final readonly class NavigationItem
{
    /**
     * @param string $route    nom de route (sans parametre obligatoire)
     * @param string $labelKey cle de traduction (domaine messages)
     * @param int    $order    ordre croissant dans le menu
     */
    public function __construct(
        public string $route,
        public string $labelKey,
        public Permission $permission,
        public int $order = 100,
    ) {
    }
}
