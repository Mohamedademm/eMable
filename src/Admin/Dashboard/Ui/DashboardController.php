<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Ui;

use App\Admin\Dashboard\Application\DashboardKpis;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tableau de bord KPI (L3-c) : lecture seule, chiffres agreges (aucune donnee personnelle).
 */
#[Route('/{_locale}/admin/dashboard', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminDashboardView)]
final class DashboardController extends AdminController
{
    public function __construct(private readonly DashboardKpis $kpis)
    {
    }

    #[Route('', name: 'admin_dashboard', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderAdmin('admin/dashboard/index.html.twig', ['kpi' => $this->kpis->get()]);
    }
}
