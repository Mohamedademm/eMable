<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Un seul champ e-mail (mot de passe oublie, renvoi du lien de verification).
 *
 * @extends AbstractType<array{email: string}>
 */
final class EmailRequestFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            'label' => 'identity.field.email',
            'constraints' => FormMessages::email(),
            'invalid_message' => 'identity.validation.email',
            'attr' => ['autocomplete' => 'email'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults());
    }
}
