<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use App\Identity\Domain\EmailAddress;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Contraintes et options partagees ; tous les messages sont des cles de traduction
 * (domaine messages), rendues par templates/identity/_form_theme.html.twig.
 */
final class FormMessages
{
    public const CSRF_INVALID = 'form.csrf_invalid';
    public const PASSWORD_MIN = 12;
    public const PASSWORD_MAX = 4096;

    /**
     * @return list<Constraint>
     */
    public static function email(): array
    {
        return [
            new Assert\NotBlank(message: 'identity.validation.required'),
            new Assert\Email(message: 'identity.validation.email', mode: Assert\Email::VALIDATION_MODE_HTML5),
            new Assert\Length(max: EmailAddress::MAX_LENGTH, maxMessage: 'identity.validation.too_long'),
        ];
    }

    /**
     * @return list<Constraint>
     */
    public static function newPassword(): array
    {
        return [
            new Assert\NotBlank(message: 'identity.validation.required'),
            new Assert\Length(
                min: self::PASSWORD_MIN,
                max: self::PASSWORD_MAX,
                minMessage: 'identity.password.too_short',
                maxMessage: 'identity.validation.too_long',
            ),
            new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'identity.password.too_weak'),
        ];
    }

    /**
     * Options communes de securite des formulaires Identity.
     *
     * Sans identifiant : jeton CSRF sans etat "submit" (Origin/Referer + double soumission),
     * convention du projet pour les formulaires anonymes. Avec identifiant (formulaires
     * authentifies) : jeton avec etat (session) propre au formulaire.
     *
     * @return array<string, mixed>
     */
    public static function defaults(?string $csrfTokenId = null): array
    {
        $defaults = [
            'csrf_protection' => true,
            'csrf_message' => self::CSRF_INVALID,
            'translation_domain' => 'messages',
            'attr' => ['novalidate' => 'novalidate'],
        ];
        if (null !== $csrfTokenId) {
            $defaults['csrf_token_id'] = $csrfTokenId;
        }

        return $defaults;
    }
}
