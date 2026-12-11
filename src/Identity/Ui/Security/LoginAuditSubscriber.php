<?php

declare(strict_types=1);

namespace App\Identity\Ui\Security;

use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\UserRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Audit des connexions (verdict Lot 1) : succes, echec, blocage par le limiteur, 2e facteur.
 *
 * - Jamais de mot de passe, de code ni d'adresse en clair dans le journal : une adresse saisie n'est conservee
 *   que sous forme d'EMPREINTE HMAC (cle = secret de l'application) qui permet de correler des essais contre
 *   une meme adresse sans la reveler (ni creer un oracle d'existence de compte pour qui lirait le journal).
 * - L'acteur n'est renseigne que si le compte existe.
 * - Les blocages (potentiellement des milliers de requetes d'un attaquant) ne sont inscrits qu'UNE fois par
 *   fenetre de blocage et par (IP, adresse) : le journal append-only ne doit pas devenir un vecteur de saturation.
 */
final class LoginAuditSubscriber implements EventSubscriberInterface
{
    /** Duree de la fenetre de deduplication des blocages (= intervalle du limiteur de connexion). */
    private const BLOCK_DEDUP_SECONDS = 900;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly CacheInterface $cache,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LoginFailureEvent::class => 'onLoginFailure',
            TwoFactorAuthenticationEvents::COMPLETE => 'onSecondFactorComplete',
            TwoFactorAuthenticationEvents::FAILURE => 'onSecondFactorFailure',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $this->audit->record('identity.login.succeeded', $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122(), context: [
            'firewall' => $event->getFirewallName(),
            'method' => (new \ReflectionClass($event->getAuthenticator()))->getShortName(),
        ]);
        $this->entityManager->flush();
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        $request = $event->getRequest();
        $identifier = $this->identifier($event, $request);
        $fingerprint = $this->fingerprint($identifier);

        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            $first = false;
            $this->cache->get('login_blocked.'.hash('sha256', ($request->getClientIp() ?? '-').'|'.$fingerprint), function (ItemInterface $item) use (&$first): bool {
                $item->expiresAfter(self::BLOCK_DEDUP_SECONDS);
                $first = true;

                return true;
            });
            if (!$first) {
                return;
            }
            $action = 'identity.login.blocked';
            $reason = 'throttled';
        } else {
            $action = 'identity.login.failed';
            $reason = match (true) {
                $exception instanceof InvalidCsrfTokenException => 'invalid_csrf',
                $exception instanceof AccountStatusException => 'account_status',
                default => 'bad_credentials',
            };
        }

        $known = '' !== $identifier ? $this->users->findOneByEmail($identifier) : null;
        $this->audit->record($action, $known?->getId(), subjectType: null !== $known ? 'user' : null, subjectId: $known?->getId()->toRfc4122(), context: [
            'reason' => $reason,
            'identifier_fingerprint' => $fingerprint,
            'firewall' => $event->getFirewallName(),
        ]);
        $this->entityManager->flush();
    }

    public function onSecondFactorComplete(TwoFactorAuthenticationEvent $event): void
    {
        $this->recordSecondFactor('identity.login.second_factor_succeeded', $event);
    }

    public function onSecondFactorFailure(TwoFactorAuthenticationEvent $event): void
    {
        $this->recordSecondFactor('identity.login.second_factor_failed', $event);
    }

    private function recordSecondFactor(string $action, TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if (!$user instanceof User) {
            return;
        }

        $this->audit->record($action, $user->getId(), subjectType: 'user', subjectId: $user->getId()->toRfc4122());
        $this->entityManager->flush();
    }

    private function identifier(LoginFailureEvent $event, Request $request): string
    {
        $passport = $event->getPassport();
        $badge = null !== $passport && $passport->hasBadge(UserBadge::class) ? $passport->getBadge(UserBadge::class) : null;
        $raw = $badge instanceof UserBadge ? $badge->getUserIdentifier() : $request->request->getString('_username');

        return mb_substr(trim($raw), 0, 255);
    }

    private function fingerprint(string $identifier): string
    {
        return '' === $identifier ? '' : substr(hash_hmac('sha256', mb_strtolower($identifier), $this->secret), 0, 16);
    }
}
