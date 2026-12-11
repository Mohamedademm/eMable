<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingTransition;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;

/**
 * Parcours de moderation (cahier §5.4), SANS ecran au Lot 2 (les ecrans arrivent au Lot 3 et reutilisent ce service) :
 * file d'attente, prise en charge automatique, publication, demande de correction, rejet, suspension, reactivation.
 * Chaque decision passe par ListingTransitionService (garde de l'etat + Voter listing.moderate + historique + audit).
 */
final class ListingModerationService
{
    public function __construct(
        private readonly ListingTransitionService $transitions,
        private readonly ListingRepository $listings,
        private readonly ActorAccess $access,
    ) {
    }

    /**
     * File de moderation (soumises et en cours de controle, les plus anciennes d'abord), reservee aux moderateurs.
     *
     * @return list<Listing>
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function queue(User $moderator): array
    {
        $this->access->assertGranted($moderator, Permission::ListingModerate->value);

        return array_values(array_filter(
            $this->listings->findModerationQueue(),
            fn (Listing $listing): bool => $this->access->isGranted($moderator, Permission::ListingModerate->value, $listing),
        ));
    }

    /**
     * Controle automatique a la reception : prend en charge une annonce soumise (acteur systeme).
     */
    public function intake(Listing $listing): void
    {
        $this->transitions->apply($listing, ListingTransition::StartModeration, null);
    }

    public function publish(Listing $listing, User $moderator): void
    {
        $this->transitions->apply($listing, ListingTransition::Publish, $moderator);
    }

    public function requestCorrection(Listing $listing, User $moderator, string $reason): void
    {
        $this->transitions->apply($listing, ListingTransition::RequestCorrection, $moderator, $reason);
    }

    public function reject(Listing $listing, User $moderator, string $reason): void
    {
        $this->transitions->apply($listing, ListingTransition::Reject, $moderator, $reason);
    }

    public function suspend(Listing $listing, User $moderator, string $reason): void
    {
        $this->transitions->apply($listing, ListingTransition::Suspend, $moderator, $reason);
    }

    public function reactivate(Listing $listing, User $moderator): void
    {
        $this->transitions->apply($listing, ListingTransition::Reactivate, $moderator);
    }
}
