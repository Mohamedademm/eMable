<?php

declare(strict_types=1);

namespace App\Admin\Shell\Application;

use App\Identity\Domain\Permission;

final class ShellNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_home', 'admin.nav.home', Permission::AdminAccess, 5)];
    }
}
