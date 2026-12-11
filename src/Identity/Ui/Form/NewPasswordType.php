<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Nouveau mot de passe saisi deux fois (inscription, reinitialisation, changement).
 *
 * @extends AbstractType<string>
 */
final class NewPasswordType extends AbstractType
{
    public function getParent(): string
    {
        return RepeatedType::class;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'type' => PasswordType::class,
            'mapped' => false,
            'invalid_message' => 'identity.password.mismatch',
            'first_options' => [
                'label' => 'identity.field.new_password',
                'help' => 'identity.password.help',
                'constraints' => FormMessages::newPassword(),
                'attr' => ['autocomplete' => 'new-password'],
            ],
            'second_options' => [
                'label' => 'identity.field.new_password_repeat',
                'attr' => ['autocomplete' => 'new-password'],
            ],
        ]);
    }
}
