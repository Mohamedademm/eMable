<?php

declare(strict_types=1);

namespace App\Admin\Shell\Ui;

use App\Identity\Domain\Permission;

/**
 * Permission RoleCatalog exigee par une action (ou toute une classe) du back-office (L3-e).
 *
 * Declaration ET application : AdminPermissionGuard lit cet attribut avant l'appel du controleur et refuse (403) si la
 * permission manque, ou si une route d'administration n'en declare AUCUNE (jamais d'acces par defaut). Plusieurs
 * attributs = toutes les permissions sont exigees. Jamais un `ROLE_` en dur.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class RequiresPermission
{
    public function __construct(public readonly Permission $permission)
    {
    }
}
