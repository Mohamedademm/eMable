<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use App\Identity\Domain\EmailAddress;
use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Identity\Ui\Mailer\IdentityMailer;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * SEUL point d'ecriture des actions d'administration sur un compte (L3-g) : suspendre / reactiver, envoyer un lien de
 * reinitialisation du mot de passe (jamais le mot de passe), reinitialiser le second facteur, changer le role plateforme.
 *
 * Regles (verifiees ICI, jamais dans l'interface) :
 *  - l'acteur a la permission de l'action (RoleCatalog) ; compte ferme = rien ;
 *  - on ne se suspend, ne se retrograde et ne se reinitialise pas soi-meme ;
 *  - seul un SUPER_ADMIN agit sur un SUPER_ADMIN ;
 *  - le DERNIER SUPER_ADMIN actif ne peut etre ni suspendu ni retrograde : verifie sous verrou de ligne sur tous les
 *    super-administrateurs (deux retraits simultanes se serialisent, le second voit l'etat du premier).
 * Chaque action ecrit sa ligne d'audit dans la meme transaction que l'etat.
 */
#[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
class UserAdminService
{
    public const REASON_MAX = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly IdentityMailer $identityMailer,
        private readonly UserAdminMailer $adminMailer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function suspend(User $actor, User $target, ?string $reason = null): void
    {
        $this->assertCanAct($actor, $target, Permission::AdminUsersManage, true);
        $reason = $this->cleanReason($reason);
        if ($target->isSuspended()) {
            return;
        }

        $this->write(function () use ($actor, $target, $reason): void {
            $target->suspend($this->clock->now());
            $this->record('admin.user.suspended', $actor, $target, null !== $reason ? ['reason' => $reason] : []);
        }, $this->isSuperAdmin($target) ? $target : null);
    }

    public function reinstate(User $actor, User $target): void
    {
        $this->assertCanAct($actor, $target, Permission::AdminUsersManage, false);
        if (!$target->isSuspended()) {
            return;
        }

        $this->write(function () use ($actor, $target): void {
            $target->reinstate();
            $this->record('admin.user.reinstated', $actor, $target);
        });
    }

    /**
     * Envoie le lien de reinitialisation (a usage unique, delai du bundle) a l'adresse du compte. Le mot de passe actuel
     * n'est ni lu ni modifie ; les sessions ouvertes restent (le lien ne prouve rien tant qu'il n'est pas utilise).
     */
    public function sendPasswordReset(User $actor, User $target): void
    {
        $this->assertCanAct($actor, $target, Permission::AdminUsersManage, true);

        try {
            $token = $this->resetPasswordHelper->generateResetToken($target);
        } catch (ResetPasswordExceptionInterface) {
            throw UserAdminError::resetThrottled();
        }

        // L'AUDIT D'ABORD : la trace de l'action privilegiee est ecrite (et validee) AVANT que le moindre message parte ;
        // un echec d'envoi ne peut donc pas laisser un lien valide, ou une tentative, sans ligne d'audit.
        $this->record('admin.user.password_reset_sent', $actor, $target);
        $this->entityManager->flush();

        try {
            $this->identityMailer->send($target->getEmail(), IdentityMailer::RESET_PASSWORD, $target->getLocale(), [
                'reset_url' => $this->urlGenerator->generate('app_reset_password', [
                    '_locale' => $target->getLocale(),
                    'token' => $token->getToken(),
                ], UrlGeneratorInterface::ABSOLUTE_URL),
                'expires_key' => $token->getExpirationMessageKey(),
                'expires_data' => $token->getExpirationMessageData(),
            ]);
        } catch (\Throwable $error) {
            $this->logger->error('Password reset mail could not be sent.', ['user' => $target->getId()->toRfc4122(), 'error' => $error::class]);

            throw $error;
        } finally {
            $token->clearToken();
        }
    }

    /**
     * Reinitialisation du second facteur (action SUPER_ADMIN : permission `admin.roles.manage`). Double confirmation :
     * l'adresse du compte doit etre retapee en toutes lettres. Efface le secret et les codes de secours, revoque les
     * sessions ouvertes et previent l'utilisateur par e-mail. Un compte plateforme est ensuite renvoye a l'enrolement.
     */
    public function resetSecondFactor(User $actor, User $target, string $typedEmail): void
    {
        $this->assertCanAct($actor, $target, Permission::AdminRolesManage, true);
        try {
            $typed = EmailAddress::normalize($typedEmail);
        } catch (IdentityError) {
            throw UserAdminError::confirmationMismatch();
        }
        if (!hash_equals($target->getEmail(), $typed)) {
            throw UserAdminError::confirmationMismatch();
        }
        if (!$target->isTotpAuthenticationEnabled() && !$target->hasPendingTotpEnrollment()) {
            throw UserAdminError::noSecondFactor();
        }

        $this->write(function () use ($actor, $target): void {
            $target->disableTotp();
            $target->revokeSessions();
            $this->record('admin.user.mfa_reset', $actor, $target);
        });

        try {
            $this->adminMailer->sendMfaResetNotice($target);
        } catch (\Throwable $error) {
            // Le second facteur EST reinitialise (audite) : un echec de mise en file de l'alerte est journalise, jamais defait.
            $this->logger->error('MFA reset notice could not be queued.', ['user' => $target->getId()->toRfc4122(), 'error' => $error::class]);
        }
    }

    /**
     * Remplace le role plateforme du compte par $role (null = plus aucun role plateforme). Action `admin.roles.manage`.
     */
    public function changePlatformRole(User $actor, User $target, ?string $role): void
    {
        $this->assertCanAct($actor, $target, Permission::AdminRolesManage, true);
        if (null !== $role && !RoleCatalog::isPlatformRole($role)) {
            throw UserAdminError::unknownRole();
        }
        if (null !== $role && !$target->isVerified()) {
            throw UserAdminError::notVerified();
        }
        $before = $target->getPlatformRoles();
        $after = null === $role ? [] : [$role];
        if ($before === $after) {
            return;
        }

        $losesSuperAdmin = $this->isSuperAdmin($target) && RoleCatalog::ROLE_SUPER_ADMIN !== $role;
        $this->write(function () use ($actor, $target, $before, $after): void {
            foreach ($before as $old) {
                $target->revokePlatformRole($old);
            }
            foreach ($after as $new) {
                $target->grantPlatformRole($new);
            }
            // Une retrogradation doit couper les sessions deja ouvertes avec l'ancien role.
            $target->revokeSessions();
            $this->record('admin.user.role_changed', $actor, $target, ['before' => $before, 'after' => $after]);
        }, $losesSuperAdmin ? $target : null);
    }

    // --- Gardes -----------------------------------------------------------------------------

    private function assertCanAct(User $actor, User $target, Permission $permission, bool $forbidSelf): void
    {
        if ($actor->isClosed() || $actor->isSuspended() || !RoleCatalog::platformRolesGrant($actor->getRoles(), $permission)) {
            throw UserAdminError::forbidden();
        }
        if ($forbidSelf && $actor->getId()->equals($target->getId())) {
            throw UserAdminError::selfAction();
        }
        if ($target->isClosed()) {
            throw UserAdminError::accountClosed();
        }
        if ($this->isSuperAdmin($target) && !$this->isSuperAdmin($actor)) {
            throw UserAdminError::superAdminProtected();
        }
    }

    private function isSuperAdmin(User $user): bool
    {
        return \in_array(RoleCatalog::ROLE_SUPER_ADMIN, $user->getPlatformRoles(), true);
    }

    /**
     * Ecriture atomique. Quand $leavingSuperAdmin est fourni (suspension ou retrogradation d'un SUPER_ADMIN), tous les
     * super-administrateurs sont verrouilles puis comptes : s'il n'en resterait aucun d'actif, rien n'est ecrit.
     *
     * @param \Closure(): void $mutation modifie le domaine et enregistre l'audit (persist), sans flush
     */
    private function write(\Closure $mutation, ?User $leavingSuperAdmin = null): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            if (null !== $leavingSuperAdmin) {
                $this->assertAnotherActiveSuperAdminRemains($leavingSuperAdmin);
            }
            $mutation();
            $this->entityManager->flush();
            $connection->commit();
        } catch (UserAdminError $refused) {
            // Refus metier AVANT toute ecriture : l'EntityManager reste utilisable (aucun flush n'a eu lieu).
            $connection->rollBack();

            throw $refused;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->close();

            throw $error;
        }
    }

    private function assertAnotherActiveSuperAdminRemains(User $leaving): void
    {
        $connection = $this->entityManager->getConnection();
        // Verrou de TOUTES les lignes super-admin : une retrogradation concurrente attend ici la fin de la premiere.
        $rows = $connection->fetchAllAssociative(
            "SELECT id, closed_at, suspended_at FROM app_user WHERE roles::jsonb @> '[\"ROLE_SUPER_ADMIN\"]'::jsonb ORDER BY id FOR UPDATE",
        );
        $leavingId = $leaving->getId()->toRfc4122();
        $others = 0;
        foreach ($rows as $row) {
            if (strtolower((string) $row['id']) !== $leavingId && null === $row['closed_at'] && null === $row['suspended_at']) {
                ++$others;
            }
        }
        if (0 === $others) {
            throw UserAdminError::lastSuperAdmin();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function record(string $action, User $actor, User $target, array $context = []): void
    {
        $this->audit->record($action, $actor->getId(), null, 'user', $target->getId()->toRfc4122(), $context);
    }

    private function cleanReason(?string $reason): ?string
    {
        $reason = null === $reason ? null : trim($reason);
        if (null === $reason || '' === $reason) {
            return null;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw UserAdminError::reasonInvalid();
        }

        return $reason;
    }
}
