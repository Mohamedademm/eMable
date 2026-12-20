<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use App\Identity\Domain\Organization;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Profil PUBLIC d'une agence (L4-j). `enabled` est decoche par defaut : un profil n'est jamais publie sans choix explicite.
 * Le logo n'est PAS controle ici (la taille/le type sont controles par OrganizationLogoProcessor sur le contenu reel du fichier).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class OrganizationProfileFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('enabled', CheckboxType::class, [
                'label' => 'org.profile.field.enabled',
                'help' => 'org.profile.help.enabled',
                'required' => false,
            ])
            ->add('description', TextareaType::class, [
                'label' => 'org.profile.field.description',
                'required' => false,
                'constraints' => [new Assert\Length(max: Organization::PUBLIC_DESCRIPTION_MAX, maxMessage: 'identity.validation.too_long')],
                'attr' => ['rows' => 6, 'maxlength' => Organization::PUBLIC_DESCRIPTION_MAX],
            ])
            ->add('areas', TextType::class, [
                'label' => 'org.profile.field.areas',
                'help' => 'org.profile.help.areas',
                'required' => false,
                'constraints' => [new Assert\Length(max: Organization::PUBLIC_AREAS_MAX, maxMessage: 'identity.validation.too_long')],
                'attr' => ['maxlength' => Organization::PUBLIC_AREAS_MAX],
            ])
            ->add('logo', FileType::class, [
                'label' => 'org.profile.field.logo',
                'help' => 'org.profile.help.logo',
                'required' => false,
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp'],
            ])
            ->add('removeLogo', CheckboxType::class, [
                'label' => 'org.profile.field.remove_logo',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('organization_profile'));
    }
}
