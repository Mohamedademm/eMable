<?php

declare(strict_types=1);

namespace App\Admin\Users\Application;

use App\Shared\Domain\DomainError;

/**
 * Refus metier d'une action d'administration sur un compte (L3-g). Le code est une cle de traduction ; aucun parametre
 * sensible (ni adresse, ni identifiant).
 */
final class UserAdminError extends DomainError
{
    public static function forbidden(): self
    {
        return new self('admin.users.error.forbidden', 'The actor may not perform this action.');
    }

    public static function selfAction(): self
    {
        return new self('admin.users.error.self_action', 'An administrator cannot target their own account.');
    }

    public static function superAdminProtected(): self
    {
        return new self('admin.users.error.super_admin_protected', 'Only a super administrator may act on a super administrator.');
    }

    public static function lastSuperAdmin(): self
    {
        return new self('admin.users.error.last_super_admin', 'The last active super administrator cannot be suspended or demoted.');
    }

    public static function accountClosed(): self
    {
        return new self('admin.users.error.account_closed', 'The account is closed.');
    }

    public static function notVerified(): self
    {
        return new self('admin.users.error.not_verified', 'A platform role needs a verified account.');
    }

    public static function unknownRole(): self
    {
        return new self('admin.users.error.unknown_role', 'Unknown platform role.');
    }

    public static function confirmationMismatch(): self
    {
        return new self('admin.users.error.confirmation_mismatch', 'The typed address does not match the account.');
    }

    public static function noSecondFactor(): self
    {
        return new self('admin.users.error.no_second_factor', 'The account has no second factor to reset.');
    }

    public static function resetThrottled(): self
    {
        return new self('admin.users.error.reset_throttled', 'A reset link was requested too recently.');
    }

    public static function reasonInvalid(): self
    {
        return new self('admin.users.error.reason_invalid', 'The reason is longer than 500 characters.');
    }
}
