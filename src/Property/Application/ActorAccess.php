<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\User;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Interroge les Voters (PropertyVoter, ListingVoter, OrganizationVoter, PlatformPermissionVoter) pour un acteur
 * EXPLICITE, sans dependre de la session HTTP : meme decision depuis un controleur, une commande ou un test.
 */
final class ActorAccess
{
    public function __construct(private readonly AccessDecisionManagerInterface $decisionManager)
    {
    }

    public function isGranted(User $actor, string $attribute, mixed $subject = null): bool
    {
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());

        return $this->decisionManager->decide($token, [$attribute], $subject);
    }

    /**
     * @throws AccessDeniedException
     */
    public function assertGranted(User $actor, string $attribute, mixed $subject = null): void
    {
        if (!$this->isGranted($actor, $attribute, $subject)) {
            $exception = new AccessDeniedException(\sprintf('Permission "%s" refused.', $attribute));
            $exception->setAttributes([$attribute]);
            $exception->setSubject($subject);

            throw $exception;
        }
    }
}
