<?php

declare(strict_types=1);

namespace App\Property\Ui\Form;

use App\Identity\Ui\Form\FormMessages;
use App\Property\Domain\PropertyType;
use App\Property\Ui\Support\ReferenceChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Etape "Type de bien". Valeur envoyee = code du referentiel : un code inconnu ou inactif est refuse par le formulaire.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TypeFormType extends AbstractType
{
    public function __construct(private readonly ReferenceChoices $choices)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $locale = $this->choices->locale();
        $builder->add('type', ChoiceType::class, [
            'label' => 'wizard.field.type',
            'choices' => $this->choices->types(),
            'choice_value' => static fn (?PropertyType $type): ?string => $type?->getCode(),
            'choice_label' => static fn (PropertyType $type): string => $type->getName()->for($locale),
            'choice_translation_domain' => false,
            'expanded' => true,
            'multiple' => false,
            'invalid_message' => 'identity.validation.choice',
            'constraints' => [new Assert\NotBlank(message: 'identity.validation.required')],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('wizard_type'));
    }
}
