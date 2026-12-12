<?php

declare(strict_types=1);

namespace App\Property\Ui\Form;

use App\Identity\Ui\Form\FormMessages;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Etape "Contact" : nom, telephone, e-mail de contact de l'annonce (au moins un des deux derniers a la soumission,
 * controle par ListingCompleteness). Memes formats que Listing::changeContact.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ContactFormType extends AbstractType
{
    public const PHONE = '/^\+?[0-9][0-9 ().-]{5,28}$/D';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('contactName', TextType::class, [
                'label' => 'wizard.field.contact_name',
                'required' => false,
                'constraints' => [new Assert\Length(max: 120, maxMessage: 'identity.validation.too_long')],
                'attr' => ['maxlength' => 120, 'autocomplete' => 'name'],
            ])
            ->add('contactPhone', TelType::class, [
                'label' => 'wizard.field.contact_phone',
                'help' => 'wizard.help.contact_phone',
                'required' => false,
                'constraints' => [new Assert\Regex(pattern: self::PHONE, message: 'wizard.validation.phone')],
                'attr' => ['maxlength' => 30, 'autocomplete' => 'tel'],
            ])
            ->add('contactEmail', EmailType::class, [
                'label' => 'wizard.field.contact_email',
                'required' => false,
                'constraints' => [
                    new Assert\Email(message: 'identity.validation.email', mode: Assert\Email::VALIDATION_MODE_HTML5),
                    new Assert\Length(max: 180, maxMessage: 'identity.validation.too_long'),
                ],
                'attr' => ['maxlength' => 180, 'autocomplete' => 'email'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('wizard_contact'));
    }
}
