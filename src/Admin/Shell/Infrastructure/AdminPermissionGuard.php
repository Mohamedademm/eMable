<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure;

use App\Admin\Shell\Ui\RequiresPermission;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Application des permissions du back-office, AVANT le controleur (L3-e) :
 *  - une route d'administration SANS #[RequiresPermission] est refusee (403) : jamais d'acces par defaut ;
 *  - chaque permission declaree doit etre accordee (RoleCatalog via les Voters) ; sinon 403 (anonyme : redirection
 *    vers la connexion par le pare-feu).
 * Un drapeau de fonctionnalite n'est jamais un controle d'acces : seule la permission decide.
 */
final class AdminPermissionGuard implements EventSubscriberInterface
{
    public function __construct(private readonly AuthorizationCheckerInterface $authorization)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onKernelController', 0]];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $controller = $event->getController();
        $object = \is_array($controller) ? $controller[0] : $controller;
        $class = \is_object($object) && !$object instanceof \Closure ? $object::class : null;

        if (!AdminArea::isAdminRoute($request, $class)) {
            return;
        }

        $declared = $event->getAttributes()[RequiresPermission::class] ?? [];
        if ([] === $declared) {
            throw new AccessDeniedException('Admin route without a declared permission.');
        }

        if (!$this->authorization->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw new AccessDeniedException('Admin area requires a fully authenticated user.');
        }

        foreach ($declared as $requirement) {
            \assert($requirement instanceof RequiresPermission);
            if (!$this->authorization->isGranted($requirement->permission->value)) {
                throw new AccessDeniedException(\sprintf('Missing permission "%s".', $requirement->permission->value));
            }
        }
    }
}
