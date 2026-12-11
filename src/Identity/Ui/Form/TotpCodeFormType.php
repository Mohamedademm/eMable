<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Code TOTP a 6 chiffres (confirmation d'activation, regeneration des codes de secours,
 * desactivation). Option "with_password" : exige aussi le mot de passe actuel.
 * Toujours authentifie : l'identifiant CSRF (avec etat) est impose par l'appelant.
 *
 * @extends AbstractType<array{code: string}>
 */
final class TotpCodeFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (true === $options['with_password']) {
            $builder->add('currentPassword', PasswordType::class, CurrentPassword::options());
        }
        $builder->add('code', TextType::class, [
            'label' => 'identity.mfa.field.code',
            'help' => 'identity.mfa.field.code_help',
            'constraints' => [
                new Assert\NotBlank(message: 'identity.validation.required'),
                new Assert\Regex(pattern: '/^\d{6}$/D', message: 'identity.mfa.code_format'),
            ],
            'attr' => [
                'autocomplete' => 'one-time-code',
                'inputmode' => 'numeric',
                'pattern' => '[0-9]{6}',
                'maxlength' => 6,
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults());
        $resolver->setDefault('with_password', false);
        $resolver->setAllowedTypes('with_password', 'bool');
        $resolver->setRequired('csrf_token_id');
        $resolver->setAllowedTypes('csrf_token_id', 'string');
    }
}
