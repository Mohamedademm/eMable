<?php

declare(strict_types=1);

namespace App\Admin\Shell\Ui;

use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/{_locale}/admin', requirements: ['_locale' => self::LOCALES])]
final class AdminHomeController extends AdminController
{
    #[Route('', name: 'admin_home', methods: ['GET'])]
    #[RequiresPermission(Permission::AdminAccess)]
    public function index(): Response
    {
        return $this->renderAdmin('admin/_layout/home.html.twig');
    }
}
