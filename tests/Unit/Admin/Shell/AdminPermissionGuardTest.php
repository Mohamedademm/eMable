<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Shell;

use App\Admin\Shell\Infrastructure\AdminPermissionGuard;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Echec ferme : une route d'administration SANS permission declaree est refusee a l'execution, meme pour un
 * super-administrateur (jamais d'acces par defaut).
 */
final class AdminPermissionGuardTest extends TestCase
{
    public function testAdminRouteWithoutDeclaredPermissionIsRefusedEvenForAnEverythingGrantingChecker(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->guard(grants: true)->onKernelController($this->event(new class {
            public function __invoke(): void
            {
            }
        }, 'admin_undeclared'));
    }

    public function testDeclaredPermissionIsRequired(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->guard(grants: false)->onKernelController($this->event(new class {
            #[RequiresPermission(Permission::AdminAuditView)]
            public function __invoke(): void
            {
            }
        }, 'admin_declared'));
    }

    public function testDeclaredAndGrantedPermissionPasses(): void
    {
        $this->guard(grants: true)->onKernelController($this->event(new class {
            #[RequiresPermission(Permission::AdminAuditView)]
            public function __invoke(): void
            {
            }
        }, 'admin_declared'));

        $this->addToAssertionCount(1);
    }

    public function testNonAdminRouteIsNotConcerned(): void
    {
        $this->guard(grants: false)->onKernelController($this->event(new class {
            public function __invoke(): void
            {
            }
        }, 'app_home', '/fr/'));

        $this->addToAssertionCount(1);
    }

    private function guard(bool $grants): AdminPermissionGuard
    {
        $checker = new class($grants) implements AuthorizationCheckerInterface {
            public function __construct(private readonly bool $grants)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return $this->grants;
            }
        };

        return new AdminPermissionGuard($checker);
    }

    private function event(callable $controller, string $route, string $path = '/fr/admin/x'): ControllerEvent
    {
        $request = Request::create($path);
        $request->attributes->set('_route', $route);

        return new ControllerEvent(
            $this->createStub(KernelInterface::class),
            $controller,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
