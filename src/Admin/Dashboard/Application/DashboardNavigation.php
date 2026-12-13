<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class DashboardNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_dashboard', 'admin.nav.dashboard', Permission::AdminDashboardView, 10)];
    }
}
