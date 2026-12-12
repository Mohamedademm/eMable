<?php

declare(strict_types=1);

namespace App\Property\Ui\Form;

use App\Identity\Ui\Form\FormMessages;
use App\Property\Domain\Amenity;
use App\Property\Ui\Support\ReferenceChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Etape "Caracteristiques" : surfaces (m2), pieces, etage, annee, neuf, equipements. Bornes identiques a PropertyDetails
 * (le domaine reste l'autorite). La completude (surface, pieces selon le type) est controlee a la soumission, pas ici.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DetailsFormType extends AbstractType
{
    /** @var array<string, array{0: int, 1: int}> champ => [min, max], comme PropertyDetails */
    private const NUMBERS = [
        'livingArea' => [1, 1_000_000],
        'landArea' => [1, 100_000_000],
        'rooms' => [0, 99],
        'bedrooms' => [0, 99],
        'bathrooms' => [0, 99],
        'floor' => [-5, 200],
        'yearBuilt' => [1800, 2100],
    ];

    public function __construct(private readonly ReferenceChoices $choices)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (self::NUMBERS as $field => [$min, $max]) {
            $builder->add($field, IntegerType::class, [
                'label' => 'wizard.field.'.$field,
                'required' => false,
                'invalid_message' => 'wizard.validation.number',
                'constraints' => [new Assert\Range(min: $min, max: $max, notInRangeMessage: 'wizard.validation.out_of_range')],
                'attr' => ['inputmode' => 'numeric', 'min' => $min, 'max' => $max],
            ]);
        }

        $locale = $this->choices->locale();
        $builder
            ->add('newBuild', CheckboxType::class, [
                'label' => 'wizard.field.new_build',
                'required' => false,
            ])
            ->add('amenities', ChoiceType::class, [
                'label' => 'wizard.field.amenities',
                'required' => false,
                'choices' => $this->choices->amenities(),
                'choice_value' => static fn (?Amenity $amenity): ?string => $amenity?->getCode(),
                'choice_label' => static fn (Amenity $amenity): string => $amenity->getName()->for($locale),
                'choice_translation_domain' => false,
                'expanded' => true,
                'multiple' => true,
                'invalid_message' => 'identity.validation.choice',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('wizard_details'));
    }
}
