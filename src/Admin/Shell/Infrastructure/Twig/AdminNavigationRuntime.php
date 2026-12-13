<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure\Twig;

use App\Admin\Shell\Application\AdminNavigation;
use Twig\Extension\RuntimeExtensionInterface;

final class AdminNavigationRuntime implements RuntimeExtensionInterface
{
    public function __construct(private readonly AdminNavigation $navigation)
    {
    }

    /**
     * @return list<array{route: string, labelKey: string, url: string}>
     */
    public function items(): array
    {
        return $this->navigation->visibleItems();
    }
}
