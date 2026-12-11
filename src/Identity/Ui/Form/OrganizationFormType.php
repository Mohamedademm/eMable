<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creation d'une agence (le createur en devient owner).
 *
 * @extends AbstractType<array{name: string}>
 */
final class OrganizationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'org.field.name',
            'constraints' => [
                new Assert\NotBlank(message: 'identity.validation.required'),
                new Assert\Length(max: 120, maxMessage: 'identity.validation.too_long'),
            ],
            'attr' => ['autocomplete' => 'organization', 'maxlength' => 120],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('organization_create'));
    }
}
