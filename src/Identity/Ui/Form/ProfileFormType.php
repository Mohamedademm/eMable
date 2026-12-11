<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use App\Identity\Domain\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Profil : nom affiche, langue, notifications par e-mail.
 *
 * @extends AbstractType<array{displayName: ?string, locale: string, emailNotifications: bool}>
 */
final class ProfileFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        foreach (User::SUPPORTED_LOCALES as $locale) {
            $choices['account.locale.'.$locale] = $locale;
        }

        $builder
            ->add('displayName', TextType::class, [
                'label' => 'account.field.display_name',
                'required' => false,
                'constraints' => [new Assert\Length(max: 120, maxMessage: 'identity.validation.too_long')],
                'attr' => ['autocomplete' => 'name', 'maxlength' => 120],
            ])
            ->add('locale', ChoiceType::class, [
                'label' => 'account.field.locale',
                'choices' => $choices,
                'invalid_message' => 'identity.validation.choice',
                'constraints' => [
                    new Assert\NotBlank(message: 'identity.validation.required'),
                    new Assert\Choice(choices: User::SUPPORTED_LOCALES, message: 'identity.validation.choice'),
                ],
            ])
            ->add('emailNotifications', CheckboxType::class, [
                'label' => 'account.field.email_notifications',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('account_profile'));
    }
}
