<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use App\Identity\Domain\OrganizationRole;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Invitation par e-mail. Les rôles proposes sont ceux que l'acteur a le droit d'attribuer
 * (option "assignable_roles") ; le controleur re-verifie cote serveur.
 *
 * @extends AbstractType<array{email: string, role: OrganizationRole}>
 */
final class InvitationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'org.invitation.field.email',
                'constraints' => FormMessages::email(),
                'invalid_message' => 'identity.validation.email',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('role', EnumType::class, [
                'label' => 'org.invitation.field.role',
                'class' => OrganizationRole::class,
                'choices' => $options['assignable_roles'],
                'choice_label' => static fn (OrganizationRole $role): string => 'org.role.'.$role->value,
                'invalid_message' => 'identity.validation.choice',
                'constraints' => [new Assert\NotNull(message: 'identity.validation.required')],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(FormMessages::defaults('invitation_create'));
        $resolver->setRequired('assignable_roles');
        $resolver->setAllowedTypes('assignable_roles', OrganizationRole::class.'[]');
    }
}
