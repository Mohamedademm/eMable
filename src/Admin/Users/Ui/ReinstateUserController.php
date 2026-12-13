<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/{_locale}/admin/users/reinstate/{id}', name: 'admin_user_reinstate', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminUsersView)]
#[RequiresPermission(Permission::AdminUsersManage)]
final class ReinstateUserController extends UserActionController
{
    protected const ACTION = 'reinstate';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $target = $this->target($id);
        $actor = $this->currentUser();

        return $this->perform($id, fn () => $this->users->reinstate($actor, $target), 'admin.users.flash.reinstated');
    }
}
