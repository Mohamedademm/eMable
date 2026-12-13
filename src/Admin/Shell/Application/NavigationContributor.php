<?php

declare(strict_types=1);

namespace App\Admin\Shell\Application;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Un module du back-office declare ses entrees de menu en implementant cette interface (decouverte automatique :
 * aucun fichier central a modifier). Ordres reserves : tableau de bord 10, moderation 20, utilisateurs 30,
 * referentiels 40, audit 50, parametres 60, drapeaux 70.
 */
#[AutoconfigureTag('app.admin.navigation')]
interface NavigationContributor
{
    /**
     * @return list<NavigationItem>
     */
    public function navigationItems(): array;
}
