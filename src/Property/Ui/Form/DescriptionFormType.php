<?php

declare(strict_types=1);

namespace App\Property\Ui\Form;

use App\Identity\Ui\Form\FormMessages;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\PriceMode;
use App\Property\Domain\RentPeriod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Etape "Description et prix" : titre et description en TEXTE BRUT (L2-i), mode de prix explicite (cahier §6),
 * montant en dinars (jusqu'a 3 decimales : le millime), periode de loyer pour une location.
 * Le statut, le proprietaire et l'organisation n'existent pas dans ce formulaire (aucune affectation en masse).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DescriptionFormType extends AbstractType
{
    public const AMOUNT = '/^\d{1,12}(\.\d{1,3})?$/D';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'wizard.field.title',
                'help' => 'wizard.help.title',
                'constraints' => [
                    new Assert\NotBlank(message: 'identity.validation.required'),
                    new Assert\Length(max: Listing::TITLE_MAX, maxMessage: 'identity.validation.too_long'),
                ],
                'attr' => ['maxlength' => Listing::TITLE_MAX, 'autocomplete' => 'off'],
            ])
            ->add('description', TextareaType::class, [
                'label' => 'wizard.field.description',
                'help' => 'wizard.help.description',
                'constraints' => [
                    new Assert\NotBlank(message: 'identity.validation.required'),
                    new Assert\Length(max: Listing::DESCRIPTION_MAX, maxMessage: 'identity.validation.too_long'),
                ],
                'attr' => ['rows' => 10, 'maxlength' => Listing::DESCRIPTION_MAX],
            ])
            ->add('priceMode', ChoiceType::class, [
                'label' => 'wizard.field.price_mode',
                'choices' => array_combine(
                    array_map(static fn (PriceMode $mode): string => 'wizard.price_mode.'.$mode->value, PriceMode::cases()),
                    array_map(static fn (PriceMode $mode): string => $mode->value, PriceMode::cases()),
                ),
                'expanded' => true,
                'multiple' => false,
                'invalid_message' => 'identity.validation.choice',
                'constraints' => [new Assert\NotBlank(message: 'identity.validation.required')],
            ])
            ->add('amount', TextType::class, [
                'label' => 'wizard.field.amount',
                'help' => 'wizard.help.amount',
                'required' => false,
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
            ]);

        if (Operation::Rent === $options['operation']) {
            $builder->add('rentPeriod', ChoiceType::class, [
                'label' => 'wizard.field.rent_period',
                'required' => false,
                'choices' => array_combine(
                    array_map(static fn (RentPeriod $period): string => 'wizard.rent_period.'.$period->value, RentPeriod::cases()),
                    array_map(static fn (RentPeriod $period): string => $period->value, RentPeriod::cases()),
                ),
                'placeholder' => 'wizard.choose',
                'invalid_message' => 'identity.validation.choice',
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('wizard_description') + ['operation' => Operation::Sale]);
        $resolver->setAllowedTypes('operation', Operation::class);
        // Le controle du prix depend de l'operation (la periode n'existe que pour une location).
        $resolver->setDefault('constraints', static fn (Options $options): array => [
            new Assert\Callback(static function (?array $data, ExecutionContextInterface $context) use ($options): void {
                self::validatePrice($data, $context, Operation::Rent === $options['operation']);
            }),
        ]);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function validatePrice(?array $data, ExecutionContextInterface $context, bool $rent): void
    {
        if (null === $data || PriceMode::Fixed->value !== ($data['priceMode'] ?? null)) {
            return;
        }

        $amount = \is_string($data['amount'] ?? null) ? trim($data['amount']) : '';
        if ('' === $amount) {
            $context->buildViolation('identity.validation.required')->atPath('[amount]')->addViolation();
        } elseif (1 !== preg_match(self::AMOUNT, $amount) || 0.0 === (float) $amount) {
            $context->buildViolation('wizard.validation.amount')->atPath('[amount]')->addViolation();
        }

        if ($rent && !\is_string($data['rentPeriod'] ?? null)) {
            $context->buildViolation('identity.validation.required')->atPath('[rentPeriod]')->addViolation();
        }
    }
}
