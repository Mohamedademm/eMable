<?php

declare(strict_types=1);

namespace App\Property\Ui\Form;

use App\Identity\Ui\Form\FormMessages;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Ui\Support\ReferenceChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Etape "Localisation" : ville (referentiel), quartier optionnel, adresse precise et coordonnees optionnelles,
 * choix de masquer l'adresse precise (par defaut oui, cahier §6). Les regles du domaine (Property) restent
 * l'autorite : ces controles evitent seulement d'echouer apres avoir deja cree le bien.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class LocationFormType extends AbstractType
{
    public const COORDINATE = '/^-?\d{1,3}(\.\d{1,6})?$/D';

    public function __construct(private readonly ReferenceChoices $choices)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $locale = $this->choices->locale();
        $builder
            ->add('city', ChoiceType::class, [
                'label' => 'wizard.field.city',
                'choices' => $this->choices->cities(),
                'choice_value' => static fn (?City $city): ?string => $city?->getCode(),
                'choice_label' => static fn (City $city): string => $city->getName()->for($locale),
                'group_by' => static fn (City $city): string => $city->getRegion()->getName()->for($locale),
                'choice_translation_domain' => false,
                'placeholder' => 'wizard.choose',
                'invalid_message' => 'identity.validation.choice',
                'constraints' => [new Assert\NotBlank(message: 'identity.validation.required')],
            ])
            ->add('district', ChoiceType::class, [
                'label' => 'wizard.field.district',
                'help' => 'wizard.help.district',
                'required' => false,
                'choices' => $this->choices->districts(),
                'choice_value' => static fn (?District $district): ?string => $district?->getCode(),
                'choice_label' => static fn (District $district): string => $district->getName()->for($locale),
                'group_by' => static fn (District $district): string => $district->getCity()->getName()->for($locale),
                'choice_translation_domain' => false,
                'placeholder' => 'wizard.none',
                'invalid_message' => 'identity.validation.choice',
            ])
            ->add('addressLine', TextType::class, [
                'label' => 'wizard.field.address_line',
                'help' => 'wizard.help.address_line',
                'required' => false,
                'constraints' => [new Assert\Length(max: 200, maxMessage: 'identity.validation.too_long')],
                'attr' => ['maxlength' => 200, 'autocomplete' => 'off'],
            ])
            ->add('latitude', TextType::class, [
                'label' => 'wizard.field.latitude',
                'help' => 'wizard.help.coordinates',
                'required' => false,
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
            ])
            ->add('longitude', TextType::class, [
                'label' => 'wizard.field.longitude',
                'required' => false,
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
            ])
            ->add('hideExactAddress', CheckboxType::class, [
                'label' => 'wizard.field.hide_exact_address',
                'help' => 'wizard.help.hide_exact_address',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('wizard_location') + [
            'constraints' => [new Assert\Callback([self::class, 'validateConsistency'])],
        ]);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function validateConsistency(?array $data, ExecutionContextInterface $context): void
    {
        if (null === $data) {
            return;
        }

        $city = $data['city'] ?? null;
        $district = $data['district'] ?? null;
        if ($city instanceof City && $district instanceof District && !$district->getCity()->getId()->equals($city->getId())) {
            $context->buildViolation('property.location.district_outside_city')->atPath('[district]')->addViolation();
        }

        $latitude = self::coordinate($data['latitude'] ?? null);
        $longitude = self::coordinate($data['longitude'] ?? null);
        if (null === $latitude && null === $longitude) {
            return;
        }
        foreach (['latitude' => [$latitude, 90.0], 'longitude' => [$longitude, 180.0]] as $field => [$value, $limit]) {
            if (null === $value || 1 !== preg_match(self::COORDINATE, $value) || abs((float) $value) > $limit) {
                $context->buildViolation('property.location.invalid_coordinates')->atPath('['.$field.']')->addViolation();
            }
        }
    }

    private static function coordinate(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
