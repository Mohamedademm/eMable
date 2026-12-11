<?php

declare(strict_types=1);

namespace App\Identity\Ui\Form;

use App\Identity\Domain\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Chaque verification consomme un essai AVANT de comparer : au 6e essai, meme le BON mot de passe est refuse
 * (sinon la limitation ne protegerait de rien). Un mot de passe correct remet le compteur a zero.
 */
final class ThrottledCurrentPasswordValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Security $security,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly RateLimiterFactoryInterface $currentPasswordLimiter,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ThrottledCurrentPassword) {
            throw new UnexpectedTypeException($constraint, ThrottledCurrentPassword::class);
        }
        // NotBlank gere le vide : pas de double message, pas d'essai consomme.
        if (null === $value || '' === $value) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || !\is_string($value)) {
            $this->context->buildViolation($constraint->message)->addViolation();

            return;
        }

        $limiter = $this->currentPasswordLimiter->create('user-'.$user->getId()->toRfc4122());
        if (!$limiter->consume()->isAccepted()) {
            $this->context->buildViolation($constraint->throttledMessage)->addViolation();

            return;
        }

        if (!$this->hasher->isPasswordValid($user, $value)) {
            $this->context->buildViolation($constraint->message)->addViolation();

            return;
        }

        $limiter->reset();
    }
}
