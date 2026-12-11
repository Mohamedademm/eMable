<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Doctrine;

use App\Identity\Application\ActiveOrganization;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Active le filtre d'organisation a chaque requete HTTP principale (L1-b).
 *
 * - utilisateur connecte + organisation active dont il est REELLEMENT membre => filtre sur cette organisation ;
 * - sinon (anonyme, pas d'organisation, adhesion retiree/forgee) => filtre ferme : aucune donnee d'agence.
 *
 * Hors HTTP (console, worker Messenger), le filtre reste desactive : chaque traitement
 * doit restreindre explicitement ses requetes.
 */
final class ActiveOrganizationFilterSubscriber implements EventSubscriberInterface
{
    // Apres le pare-feu (priorite 8) pour connaitre l'utilisateur.
    public const PRIORITY = 4;

    public function __construct(
        private readonly Security $security,
        private readonly ActiveOrganization $activeOrganization,
        private readonly MembershipRepository $memberships,
        private readonly OrganizationFilterControl $filterControl,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', self::PRIORITY]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->activeOrganization->resolve(null);
        $this->filterControl->closeAll();

        $user = $this->security->getUser();
        $organizationId = $this->activeOrganization->requestedOrganizationId();
        if (!$user instanceof User || null === $organizationId) {
            return;
        }

        $membership = $this->memberships->findOneForUserAndOrganization($user->getId(), $organizationId);
        if (null === $membership) {
            $this->activeOrganization->clear();

            return;
        }

        $this->activeOrganization->resolve($membership);
        $this->filterControl->restrictTo($organizationId);
    }
}
