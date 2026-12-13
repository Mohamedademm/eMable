<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Admin\Users\Application\UserDirectory;
use App\Admin\Users\Application\UserFilter;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Consultation des comptes (L3-g) : liste filtree et paginee, fiche. Lecture seule ; les actions sont des POST portes
 * par des controleurs dedies (UserActionController). Jamais d'adresse IP, de mot de passe ni de secret.
 */
#[Route('/{_locale}/admin/users', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminUsersView)]
final class UsersController extends AdminController
{
    public function __construct(private readonly UserDirectory $directory)
    {
    }

    #[Route('', name: 'admin_users', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $filter = UserFilter::fromInput($request->query->all());

        return $this->renderAdmin('admin/users/index.html.twig', [
            'filter' => $filter,
            'result' => $this->directory->search($filter),
            'roles' => RoleCatalog::PLATFORM_ROLES,
            'statuses' => UserFilter::STATUSES,
        ]);
    }

    #[Route('/{id}', name: 'admin_user_show', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        $user = $this->directory->find($id);
        if (null === $user) {
            throw $this->createNotFoundException();
        }

        $actor = $this->currentUser();
        $isSelf = $actor->getId()->toRfc4122() === $user['id'];
        $targetIsSuperAdmin = \in_array(RoleCatalog::ROLE_SUPER_ADMIN, $user['roles'], true);
        $canTouch = !$isSelf && 'closed' !== $user['status'] && (!$targetIsSuperAdmin || \in_array(RoleCatalog::ROLE_SUPER_ADMIN, $actor->getRoles(), true));

        return $this->renderAdmin('admin/users/show.html.twig', [
            'user' => $user,
            'isSelf' => $isSelf,
            'canManage' => $canTouch && $this->isGranted(Permission::AdminUsersManage->value),
            'canManageRoles' => $canTouch && $this->isGranted(Permission::AdminRolesManage->value),
            'platformRoles' => RoleCatalog::PLATFORM_ROLES,
            'history' => $this->directory->recentAdminActions($id),
            'tokens' => [
                'suspend' => SuspendUserController::csrfTokenId($id),
                'reinstate' => ReinstateUserController::csrfTokenId($id),
                'password_reset' => SendPasswordResetController::csrfTokenId($id),
                'role' => ChangeRoleController::csrfTokenId($id),
            ],
        ]);
    }
}
