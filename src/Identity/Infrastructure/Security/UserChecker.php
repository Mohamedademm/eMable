<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Controles APRES verification du mot de passe uniquement (checkPostAuth) :
 * un controle avant (checkPreAuth) revelerait l'existence/l'etat d'un compte
 * a qui ne connait pas le mot de passe (enumeration).
 *
 * Les messages sont des cles de traduction (domaine "security").
 */
final class UserChecker implements UserCheckerInterface
{
    public const ACCOUNT_CLOSED = 'auth.account_closed';
    public const EMAIL_NOT_VERIFIED = 'auth.email_not_verified';
    public const ACCOUNT_SUSPENDED = 'auth.account_suspended';

    public function checkPreAuth(UserInterface $user): void
    {
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if (!$user instanceof User) {
            return;
        }

        if ($user->isClosed()) {
            throw new CustomUserMessageAccountStatusException(self::ACCOUNT_CLOSED);
        }

        // Compte suspendu par la plateforme (L3-g) : apres le mot de passe, comme "ferme" (pas d'enumeration).
        if ($user->isSuspended()) {
            throw new CustomUserMessageAccountStatusException(self::ACCOUNT_SUSPENDED);
        }

        if (!$user->isVerified()) {
            throw new CustomUserMessageAccountStatusException(self::EMAIL_NOT_VERIFIED);
        }
    }
}
