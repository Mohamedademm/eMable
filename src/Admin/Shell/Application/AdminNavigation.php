<?php

declare(strict_types=1);

namespace App\Admin\Shell\Application;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Menu du back-office filtre par PERMISSIONS (jamais par un ROLE_ en dur) : une entree dont la permission manque ou
 * dont la route n'existe pas n'est pas affichee.
 */
final class AdminNavigation
{
    /**
     * @param iterable<NavigationContributor> $contributors
     */
    public function __construct(
        #[AutowireIterator('app.admin.navigation')]
        private readonly iterable $contributors,
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return list<array{route: string, labelKey: string, url: string}>
     */
    public function visibleItems(): array
    {
        $items = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->navigationItems() as $item) {
                $items[] = $item;
            }
        }
        usort($items, static fn (NavigationItem $a, NavigationItem $b): int => [$a->order, $a->route] <=> [$b->order, $b->route]);

        $visible = [];
        foreach ($items as $item) {
            if (!$this->authorization->isGranted($item->permission->value)) {
                continue;
            }
            try {
                $url = $this->urlGenerator->generate($item->route);
            } catch (RouteNotFoundException) {
                continue;
            }
            $visible[] = ['route' => $item->route, 'labelKey' => $item->labelKey, 'url' => $url];
        }

        return $visible;
    }
}
