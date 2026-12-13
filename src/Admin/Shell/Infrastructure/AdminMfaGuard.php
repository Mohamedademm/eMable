<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * MFA obligatoire dans le back-office pour TOUT role plateforme (moderateur, support, admin, super-admin ; L3-e).
 *
 * Sans second facteur ACTIVE, TOUTE requete vers `/admin` ou `/{locale}/admin` (GET, POST, JSON, chemin encode...) est
 * redirigee (303) vers l'enrolement AVANT que le controleur s'execute : aucun traitement, aucune page. Le corps de la
 * requete n'est jamais lu. Une session dont le 2e facteur est en cours est laissee au pare-feu (scheb la renvoie vers
 * le formulaire du code). Distinct de MfaEnforcementSubscriber (Lot 1, global pour ADMIN/SUPER_ADMIN) : le moderateur et le
 * support n'ont pas de MFA exige HORS back-office, mais n'y entrent pas sans.
 */
final class AdminMfaGuard implements EventSubscriberInterface
{
    /**
     * Apres le pare-feu (8), le filtre d'organisation (4) et MfaEnforcementSubscriber (2) : celui-ci traite deja ADMIN et
     * SUPER_ADMIN (ligne d'audit `identity.mfa.access_refused`, Lot 1) ; cette garde couvre les autres roles plateforme et
     * reste, pour tous, un second filet si la premiere venait a changer.
     */
    public const PRIORITY = 1;

    public const AUDIT_ACTION = 'admin.mfa.access_refused';

    /** Cle de session : routes deja inscrites au journal (une ligne par route et par session, pas par requete). */
    private const AUDITED_SESSION_KEY = 'audit.admin_mfa_refused_routes';

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', self::PRIORITY]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!AdminArea::isAdminPath($request) && !AdminArea::isAdminRoute($request)) {
            return;
        }

        $token = $this->security->getToken();
        if (null === $token || $token instanceof TwoFactorTokenInterface) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof User || !RoleCatalog::hasPlatformRole($user->getRoles()) || $user->isTotpAuthenticationEnabled()) {
            return;
        }

        $route = $request->attributes->get('_route');
        $route = \is_string($route) ? $route : '';
        $session = $request->hasSession() ? $request->getSession() : null;
        $this->auditRefusal($user, $request, $session, $route);
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', 'identity.mfa.required');
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('app_mfa', ['_locale' => $request->getLocale()]),
            RedirectResponse::HTTP_SEE_OTHER,
        ));
    }

    /**
     * Refus inscrit au journal (acteur, route, methode ; jamais l'URL complete, qui peut porter des jetons), dedoublonne
     * par route et par session : un rafraichissement automatique ne doit pas saturer le journal append-only.
     */
    private function auditRefusal(User $user, Request $request, ?SessionInterface $session, string $route): void
    {
        if ($session instanceof SessionInterface) {
            $seen = $session->get(self::AUDITED_SESSION_KEY, []);
            $seen = \is_array($seen) ? $seen : [];
            if (\in_array($route, $seen, true)) {
                return;
            }
            $seen[] = $route;
            $session->set(self::AUDITED_SESSION_KEY, \array_slice($seen, -20));
        }

        $this->audit->record(self::AUDIT_ACTION, $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122(), context: [
            'route' => $route,
            'method' => $request->getMethod(),
            'reason' => 'mfa_required_for_platform_role',
        ]);
        $this->entityManager->flush();
    }
}
