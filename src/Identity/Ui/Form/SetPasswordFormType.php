<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Choix du mot de passe apres preuve de controle de l'adresse (clic du lien signe) : meme type
 * (double saisie) et memes contraintes que le changement et la reinitialisation.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class SetPasswordFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('plainPassword', NewPasswordType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults());
    }
}
