<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\Permission;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * SEUL chemin d'acces d'un controleur du parcours proprietaire a une annonce (les depots ne controlent pas l'acces).
 *
 * - annonce inconnue, supprimee, ou bien que l'utilisateur ne peut meme pas VOIR (tiers, autre agence, ancien membre) :
 *   404, identique dans les trois cas (on ne revele pas qu'une annonce privee existe) ;
 * - annonce visible mais permission insuffisante (ex. assistant qui veut modifier, agent qui veut soumettre) : 403.
 * La decision vient des Voters (PropertyVoter pour la visibilite, ListingVoter pour l'action), jamais d'un test local.
 */
final class ManagedListings
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
    }

    /**
     * @throws NotFoundHttpException
     * @throws AccessDeniedException
     */
    public function get(string $id, Permission $required = Permission::ListingView): Listing
    {
        if (!Uuid::isValid($id)) {
            throw new NotFoundHttpException();
        }

        $listing = $this->entityManager->find(Listing::class, Uuid::fromString($id));
        // Visibilite : sur le BIEN (PropertyVoter), pas sur l'annonce, pour qu'un moderateur ne passe pas par ce parcours.
        if (null === $listing
            || ListingStatus::Deleted === $listing->getStatus()
            || !$this->authorization->isGranted(Permission::ListingView->value, $listing->getProperty())
        ) {
            throw new NotFoundHttpException();
        }

        if (Permission::ListingView !== $required && !$this->authorization->isGranted($required->value, $listing)) {
            throw new AccessDeniedException(\sprintf('Permission "%s" refused.', $required->value));
        }

        return $listing;
    }

    public function can(Permission $permission, Listing $listing): bool
    {
        return $this->authorization->isGranted($permission->value, $listing);
    }
}
