<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Confirmation par le mot de passe actuel (actions sensibles du compte), avec limitation des essais.
 */
final class CurrentPassword
{
    /**
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return [
            'label' => 'account.field.current_password',
            'mapped' => false,
            'constraints' => [
                new Assert\NotBlank(message: 'identity.validation.required'),
                new ThrottledCurrentPassword(),
            ],
            'attr' => ['autocomplete' => 'current-password'],
        ];
    }
}
