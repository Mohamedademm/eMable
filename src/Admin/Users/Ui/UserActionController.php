<?php

declare(strict_types=1);

namespace App\Admin\Users\Ui;

use App\Admin\Shell\Ui\AdminController;
use App\Admin\Users\Application\UserAdminError;
use App\Admin\Users\Application\UserAdminService;
use App\Identity\Domain\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Base des actions d'ecriture sur un compte (L3-g) : un controleur PAR action, donc un jeton CSRF PROPRE a l'action ET
 * au compte (`admin_user_<action>_<id>`). Les regles metier vivent dans UserAdminService, jamais ici.
 */
abstract class UserActionController extends AdminController
{
    /** Nom de l'action (jeton CSRF). */
    protected const ACTION = '';

    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        protected readonly UserAdminService $users,
    ) {
    }

    public static function csrfTokenId(string $key): string
    {
        return 'admin_user_'.static::ACTION.'_'.$key;
    }

    protected function target(string $id): User
    {
        $user = $this->entityManager->find(User::class, $id);
        if (!$user instanceof User) {
            throw $this->createNotFoundException();
        }

        return $user;
    }

    /**
     * Execute l'action ; un refus metier devient un message (cle de traduction) et ne change rien.
     */
    protected function perform(string $id, \Closure $action, string $successMessage): RedirectResponse
    {
        try {
            $action();
            $this->addFlash('success', $successMessage);
        } catch (UserAdminError $error) {
            $this->addFlash('error', $error->getErrorCode());
        }

        return $this->redirectToRoute('admin_user_show', ['id' => $id]);
    }
}
