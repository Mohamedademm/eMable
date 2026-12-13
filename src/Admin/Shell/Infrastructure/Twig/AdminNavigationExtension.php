<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class AdminNavigationExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('admin_navigation', [AdminNavigationRuntime::class, 'items'])];
    }
}
