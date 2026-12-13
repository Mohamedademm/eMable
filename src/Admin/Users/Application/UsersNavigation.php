<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class UsersNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_users', 'admin.nav.users', Permission::AdminUsersView, 30)];
    }
}
