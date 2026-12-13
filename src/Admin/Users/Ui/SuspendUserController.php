<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/{_locale}/admin/users/suspend/{id}', name: 'admin_user_suspend', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminUsersView)]
#[RequiresPermission(Permission::AdminUsersManage)]
final class SuspendUserController extends UserActionController
{
    protected const ACTION = 'suspend';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $target = $this->target($id);
        $actor = $this->currentUser();
        $reason = $request->request->getString('reason');

        return $this->perform($id, fn () => $this->users->suspend($actor, $target, $reason), 'admin.users.flash.suspended');
    }
}
