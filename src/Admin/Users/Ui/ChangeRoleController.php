<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Changement du role plateforme (permission `admin.roles.manage`, SUPER_ADMIN). Valeur vide = aucun role plateforme.
 */
#[Route('/{_locale}/admin/users/role/{id}', name: 'admin_user_role', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminUsersView)]
#[RequiresPermission(Permission::AdminRolesManage)]
final class ChangeRoleController extends UserActionController
{
    protected const ACTION = 'role';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $target = $this->target($id);
        $actor = $this->currentUser();
        $role = $request->request->getString('role');

        return $this->perform($id, fn () => $this->users->changePlatformRole($actor, $target, '' === $role ? null : $role), 'admin.users.flash.role_changed');
    }
}
