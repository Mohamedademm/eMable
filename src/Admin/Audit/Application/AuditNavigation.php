<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class AuditNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_audit', 'admin.nav.audit', Permission::AdminAuditView, 50)];
    }
}
