<?php

declare(strict_types=1);

namespace App\Identity\Domain\Exception;

use App\Shared\Domain\DomainError;

/**
 * Erreurs metier du module Identity. Le code (getErrorCode) est la cle de traduction
 * a afficher ; ne jamais afficher getMessage() a l'utilisateur.
 */
final class IdentityError extends DomainError
{
    public static function invalidEmail(): self
    {
        return new self('identity.email.invalid', 'Invalid e-mail address.');
    }

    public static function unknownPlatformRole(string $role): self
    {
        return new self('identity.role.unknown', \sprintf('Unknown platform role "%s".', $role), ['role' => $role]);
    }

    public static function unsupportedLocale(string $locale): self
    {
        return new self('identity.locale.unsupported', \sprintf('Unsupported locale "%s".', $locale), ['locale' => $locale]);
    }

    public static function accountClosed(): self
    {
        return new self('identity.account.closed', 'Account is closed.');
    }

    public static function totpNotEnrolled(): self
    {
        return new self('identity.mfa.not_enrolled', 'TOTP enrollment has not been started.');
    }

    public static function invalidOrganizationName(): self
    {
        return new self('identity.organization.invalid_name', 'Invalid organization name.');
    }

    public static function invalidSlug(): self
    {
        return new self('identity.organization.invalid_slug', 'Invalid organization slug.');
    }

    public static function invitationExpired(): self
    {
        return new self('identity.invitation.expired', 'Invitation has expired.');
    }

    public static function invitationAlreadyAccepted(): self
    {
        return new self('identity.invitation.already_accepted', 'Invitation was already accepted.');
    }

    public static function invitationRevoked(): self
    {
        return new self('identity.invitation.revoked', 'Invitation was revoked.');
    }

    public static function invitationEmailMismatch(): self
    {
        return new self('identity.invitation.email_mismatch', 'Invitation was issued for another e-mail address.');
    }

    public static function invitationInvalidToken(): self
    {
        return new self('identity.invitation.invalid_token', 'Invitation token does not match.');
    }

    public static function lastOwner(): self
    {
        return new self('identity.membership.last_owner', 'An organization must keep at least one owner.');
    }
}
