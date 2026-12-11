<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Validator\Constraint;

/**
 * Mot de passe actuel de l'utilisateur connecte, avec limitation des essais (5 / 15 min, par utilisateur).
 * Remplace Symfony\Component\Security\Core\Validator\Constraints\UserPassword : une session volee ne doit pas
 * permettre de deviner le mot de passe par force brute via les formulaires du compte.
 */
final class ThrottledCurrentPassword extends Constraint
{
    public string $message = 'account.password.current_invalid';
    public string $throttledMessage = 'identity.mfa.too_many_attempts';

    public function validatedBy(): string
    {
        return ThrottledCurrentPasswordValidator::class;
    }
}
