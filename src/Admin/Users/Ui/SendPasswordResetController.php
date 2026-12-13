<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Envoie le LIEN de reinitialisation a l'adresse du compte (jamais un mot de passe, jamais le lien a l'administrateur).
 */
#[Route('/{_locale}/admin/users/password-reset/{id}', name: 'admin_user_password_reset', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminUsersView)]
#[RequiresPermission(Permission::AdminUsersManage)]
final class SendPasswordResetController extends UserActionController
{
    protected const ACTION = 'password_reset';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $target = $this->target($id);
        $actor = $this->currentUser();

        return $this->perform($id, fn () => $this->users->sendPasswordReset($actor, $target), 'admin.users.flash.password_reset_sent');
    }
}
