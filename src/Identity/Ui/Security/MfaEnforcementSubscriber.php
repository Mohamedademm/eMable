<?php

declare(strict_types=1);

namespace App\Identity\Ui\Security;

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
 * MFA obligatoire pour les rôles RoleCatalog::MFA_REQUIRED_ROLES (ROLE_ADMIN, ROLE_SUPER_ADMIN).
 *
 * Un utilisateur connecte qui a un de ces rôles SANS MFA actif n'accede a RIEN d'autre que
 * l'activation du MFA et la deconnexion : toute autre requete (dont /admin) est redirigee vers
 * la page d'activation (303). Les utilisateurs avec MFA actif passent par le 2e facteur scheb.
 */
final class MfaEnforcementSubscriber implements EventSubscriberInterface
{
    /** Apres le pare-feu (8) et le filtre d'organisation (4). */
    public const PRIORITY = 2;

    /** Routes accessibles tant que le MFA n'est pas actif. */
    public const ALLOWED_ROUTES = [
        'app_mfa',
        'app_mfa_start',
        'app_mfa_confirm',
        'app_login',
        '_logout_main',
        '2fa_login',
        '2fa_login_check',
    ];

    /** Cle de session : routes deja inscrites au journal (une ligne par route et par session, pas par requete). */
    private const AUDITED_SESSION_KEY = 'audit.mfa_refused_routes';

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

        $token = $this->security->getToken();
        if (null === $token || $token instanceof TwoFactorTokenInterface) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof User || !$user->requiresMfa() || $user->isTotpAuthenticationEnabled()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (\is_string($route) && (\in_array($route, self::ALLOWED_ROUTES, true) || str_starts_with($route, '_wdt') || str_starts_with($route, '_profiler'))) {
            return;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        $this->auditRefusal($user, $request, $session, \is_string($route) ? $route : '');
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', 'identity.mfa.required');
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('app_mfa', ['_locale' => $request->getLocale()]),
            RedirectResponse::HTTP_SEE_OTHER,
        ));
    }

    /**
     * Refus d'acces d'un admin sans MFA : inscrit au journal (acteur, route, methode ; jamais l'URL complete,
     * qui peut porter des jetons). Dedoublonne par route et par session : un rafraichissement automatique ou un
     * prechargement Turbo ne doit pas saturer le journal append-only.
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

        $this->audit->record('identity.mfa.access_refused', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122(), context: [
            'route' => $route,
            'method' => $request->getMethod(),
            'reason' => 'mfa_required_for_role',
        ]);
        $this->entityManager->flush();
    }
}
