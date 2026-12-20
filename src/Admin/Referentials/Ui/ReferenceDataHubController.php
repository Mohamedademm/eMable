<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ReferenceDataAdmin;
use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Entree des referentiels (L4, tache 4.0) : les cinq referentiels (nombre de lignes, dont actives) et l'import des delegations.
 * Lecture seule.
 */
#[Route('/{_locale}/admin/referentials', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class ReferenceDataHubController extends AdminController
{
    public function __construct(private readonly ReferenceDataAdmin $admin)
    {
    }

    #[Route('', name: 'admin_ref_hub', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderAdmin('admin/referentials/_data/hub.html.twig', [
            'kinds' => ReferenceDataAdminKind::cases(),
            'summary' => $this->admin->summary(),
        ]);
    }
}
