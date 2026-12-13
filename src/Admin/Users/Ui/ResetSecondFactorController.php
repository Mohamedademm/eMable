<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reinitialisation du second facteur (permission `admin.roles.manage`, SUPER_ADMIN), en DEUX temps : une page de
 * confirmation (GET, sans effet) puis un POST qui exige l'adresse du compte retapee et un jeton propre au compte.
 */
#[Route('/{_locale}/admin/users/mfa-reset/{id}', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID])]
#[RequiresPermission(Permission::AdminUsersView)]
#[RequiresPermission(Permission::AdminRolesManage)]
final class ResetSecondFactorController extends UserActionController
{
    protected const ACTION = 'mfa_reset';

    #[Route('', name: 'admin_user_mfa_reset_confirm', methods: ['GET'])]
    public function confirm(string $id): Response
    {
        $target = $this->target($id);

        return $this->renderAdmin('admin/users/mfa_reset.html.twig', [
            'userId' => $id,
            'email' => $target->getEmail(),
            'csrfTokenId' => self::csrfTokenId($id),
        ]);
    }

    #[Route('', name: 'admin_user_mfa_reset', methods: ['POST'])]
    public function reset(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $target = $this->target($id);
        $actor = $this->currentUser();
        $typed = $request->request->getString('confirm_email');

        return $this->perform($id, fn () => $this->users->resetSecondFactor($actor, $target, $typed), 'admin.users.flash.mfa_reset');
    }
}
