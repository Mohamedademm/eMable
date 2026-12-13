<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatusHistory;
use App\Property\Domain\ListingTransition;

/**
 * Actions du PROPRIETAIRE sur une annonce publiee (L3-m) : reserver, liberer ou annuler la reservation, marquer
 * vendue / louee, renouveler. Aucune ecriture de statut ici : tout passe par ListingTransitionService (garde de l'etat,
 * Voter, audit + historique dans la meme transaction).
 *
 * Renouveler repasse par la garde de soumission du service (completude dont "au moins une photo", doublons, emplacement
 * actif libre) : une annonce sans photo ne se renouvelle pas, et rien n'est ecrit.
 */
final class OwnerListingActions
{
    /** @var list<ListingTransition> */
    public const TRANSITIONS = [
        ListingTransition::Reserve,
        ListingTransition::ReleaseReservation,
        ListingTransition::CancelReservation,
        ListingTransition::MarkSold,
        ListingTransition::MarkRented,
        ListingTransition::Renew,
    ];

    public function __construct(private readonly ListingTransitionService $transitions)
    {
    }

    /**
     * Transitions proposables pour l'etat (et l'operation) courant ; le droit de l'utilisateur reste a verifier (Voter).
     *
     * @return list<ListingTransition>
     */
    public function offeredFor(Listing $listing): array
    {
        return array_values(array_filter(self::TRANSITIONS, static fn (ListingTransition $t): bool => $listing->canApply($t)));
    }

    /**
     * @throws PropertyError                                                    transition non proposee au proprietaire, interdite dans cet etat, annonce incomplete (photo) ou doublon
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException acteur sans permission
     */
    public function apply(Listing $listing, ListingTransition $transition, User $actor): ListingStatusHistory
    {
        if (!\in_array($transition, self::TRANSITIONS, true)) {
            // Jamais une decision de moderation par ce chemin.
            throw PropertyError::transitionForbidden($listing->getStatus()->value, $transition->value);
        }

        // "Au moins une photo" au renouvellement : garde de ListingTransitionService::assertSubmittable (unique), prouvee par
        // OwnerListingActionsTest::testRenewRequiresAPhoto.
        return $this->transitions->apply($listing, $transition, $actor);
    }
}
