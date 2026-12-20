<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class ReferentialsNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_ref_hub', 'admin.nav.referentials', Permission::AdminReferentialsManage, 40)];
    }
}
