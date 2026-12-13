<?php

declare(strict_types=1);

namespace App\Admin\Flags\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class FlagsNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_flags', 'admin.nav.flags', Permission::AdminFlagsManage, 70)];
    }
}
