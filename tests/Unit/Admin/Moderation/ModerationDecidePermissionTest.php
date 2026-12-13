<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Moderation;

use App\Admin\Moderation\Ui\ModerationController;
use App\Admin\Shell\Infrastructure\AdminPermissionGuard;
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
 * L3-e : la DECISION de moderation exige `admin.moderation.decide`, distincte de la simple consultation
 * (`admin.moderation.view`). Aucun role de la matrice n'a la vue sans la decision (le harnais fonctionnel ne peut donc
 * pas fabriquer cet utilisateur) : la preuve passe par le garde reel (AdminPermissionGuard) avec un verificateur qui
 * accorde TOUT sauf la decision, devant les VRAIS attributs des methodes du controleur.
 */
final class ModerationDecidePermissionTest extends TestCase
{
    public function testAViewOnlyUserCannotDecide(): void
    {
        $guard = new AdminPermissionGuard($this->checkerGrantingAllExcept([Permission::AdminModerationDecide]));

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage(Permission::AdminModerationDecide->value);

        $guard->onKernelController($this->event('decide', 'admin_moderation_decide', '/fr/admin/moderation/0198f000-0000-7000-8000-000000000001/publish'));
    }

    public function testAViewOnlyUserStillReadsTheQueueAndTheReviewSheet(): void
    {
        $guard = new AdminPermissionGuard($this->checkerGrantingAllExcept([Permission::AdminModerationDecide]));

        $guard->onKernelController($this->event('queue', 'admin_moderation_queue', '/fr/admin/moderation'));
        $guard->onKernelController($this->event('review', 'admin_moderation_review', '/fr/admin/moderation/0198f000-0000-7000-8000-000000000001'));

        $this->addToAssertionCount(1);
    }

    public function testADecisionIsRefusedWithoutTheViewPermissionToo(): void
    {
        $guard = new AdminPermissionGuard($this->checkerGrantingAllExcept([Permission::AdminModerationView]));

        $this->expectException(AccessDeniedException::class);

        $guard->onKernelController($this->event('decide', 'admin_moderation_decide', '/fr/admin/moderation/0198f000-0000-7000-8000-000000000001/publish'));
    }

    public function testTheDecisionAndTheTakeOverRoutesDeclareTheDecisionPermission(): void
    {
        // Toute route d'ECRITURE du controleur (POST) declare la permission de decision, jamais seulement la vue.
        $writes = 0;
        foreach ((new \ReflectionClass(ModerationController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $routes = $method->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
            foreach ($routes as $route) {
                $methods = $route->newInstance()->getMethods();
                if (!\in_array('POST', $methods, true)) {
                    continue;
                }
                ++$writes;
                $declared = array_map(
                    static fn (\ReflectionAttribute $a): Permission => $a->newInstance()->permission,
                    $method->getAttributes(\App\Admin\Shell\Ui\RequiresPermission::class),
                );
                self::assertContains(Permission::AdminModerationDecide, $declared, $method->getName().' (POST) doit declarer admin.moderation.decide.');
            }
        }
        self::assertGreaterThanOrEqual(1, $writes, 'Au moins une route d\'ecriture attendue.');
    }

    /**
     * @param list<Permission> $denied
     */
    private function checkerGrantingAllExcept(array $denied): AuthorizationCheckerInterface
    {
        $deniedValues = array_map(static fn (Permission $p): string => $p->value, $denied);

        return new class($deniedValues) implements AuthorizationCheckerInterface {
            /**
             * @param list<string> $denied
             */
            public function __construct(private readonly array $denied)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return !\in_array($attribute, $this->denied, true);
            }
        };
    }

    private function event(string $method, string $route, string $path): ControllerEvent
    {
        // Instance sans constructeur : seuls les ATTRIBUTS de la methode comptent pour le garde.
        $controller = (new \ReflectionClass(ModerationController::class))->newInstanceWithoutConstructor();
        $request = Request::create($path);
        $request->attributes->set('_route', $route);

        return new ControllerEvent(
            $this->createStub(KernelInterface::class),
            $controller->{$method}(...),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }
}
