<?php

declare(strict_types=1);

namespace App\Admin\Settings\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class SettingsNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_settings', 'admin.nav.settings', Permission::AdminSettingsManage, 60)];
    }
}
