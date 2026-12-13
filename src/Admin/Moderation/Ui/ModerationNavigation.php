<?php

declare(strict_types=1);

namespace App\Admin\Moderation\Ui;

use App\Admin\Shell\Application\NavigationContributor;
use App\Admin\Shell\Application\NavigationItem;
use App\Identity\Domain\Permission;

final class ModerationNavigation implements NavigationContributor
{
    public function navigationItems(): array
    {
        return [new NavigationItem('admin_moderation_queue', 'admin.nav.moderation', Permission::AdminModerationView, 20)];
    }
}
