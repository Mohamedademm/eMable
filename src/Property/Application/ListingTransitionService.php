<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingCompleteness;
use App\Property\Domain\ListingStatusHistory;
use App\Property\Domain\ListingTransition;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\Clock\ClockInterface;

/**
 * SEUL point d'entree des changements de statut d'une annonce (cahier §5.1). Pour chaque transition :
 *   1. garde de l'etat      : Listing::apply() (transition interdite => PropertyError) ;
 *   2. garde de l'acteur    : Voter (permission de ListingTransition::requiredPermission()) => AccessDeniedException ;
 *   3. garde de soumission  : completude + doublons pour submit/resubmit/renew (cahier §5.4) ;
 *   4. dans UNE transaction : changement d'etat + ListingStatusHistory + audit_log (jamais l'un sans l'autre).
 *
 * Une transition "systeme" (acteur null) n'est possible que pour ListingTransition::isSystemAllowed().
 */
final class ListingTransitionService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ListingRepository $listings,
        private readonly ActorAccess $access,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly ListingMediaRepository $media,
    ) {
    }

    /**
     * @throws PropertyError                                                    transition interdite, motif manquant, annonce incomplete ou doublon
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException acteur sans permission
     */
    public function apply(Listing $listing, ListingTransition $transition, ?User $actor, ?string $reason = null): ListingStatusHistory
    {
        if (null === $actor) {
            if (!$transition->isSystemAllowed()) {
                throw PropertyError::actorRequired($transition->value);
            }
        } else {
            $this->access->assertGranted($actor, $transition->requiredPermission()->value, $listing);
        }

        if (!\in_array($listing->getStatus(), $transition->sources(), true)) {
            throw PropertyError::transitionForbidden($listing->getStatus()->value, $transition->value);
        }

        if ($transition->isSubmission()) {
            $this->assertSubmittable($listing);
        }
        if (\in_array($transition, [ListingTransition::Restore, ListingTransition::Renew], true)) {
            $this->assertActiveSlotFree($listing);
        }

        $now = $this->clock->now();

        // Mutation du domaine D'ABORD (hors transaction : une regle metier refusee ne ferme pas l'EntityManager),
        // puis audit + historique + statut partent dans UN SEUL flush, donc dans une seule transaction.
        $from = $listing->getStatus();
        $history = $listing->apply($transition, $actor, $reason, $now);

        try {
            $this->audit->record(
                $transition->auditAction(),
                $actor?->getId(),
                $listing->getProperty()->getOrganization()?->getId(),
                'listing',
                $listing->getId()->toRfc4122(),
                ['reference' => $listing->getReference(), 'from' => $from->value, 'to' => $listing->getStatus()->value, 'reason' => $history->getReason(), 'system' => null === $actor],
            );
            $this->entityManager->flush();

            return $history;
        } catch (OptimisticLockException $e) {
            throw PropertyError::concurrentModification();
        } catch (UniqueConstraintViolationException $e) {
            if (ListingRepository::isActiveSlotViolation($e)) {
                throw PropertyError::activeListingExists($listing->getOperation()->value);
            }

            throw $e;
        }
    }

    /**
     * Tache d'expiration : passe en "expiree" les annonces publiees dont la fin de publication est atteinte.
     *
     * Isolee par annonce : un perdant de concurrence (ou une transition devenue interdite) est ignore et le lot continue.
     * Un echec de flush ferme l'EntityManager (Doctrine) : on s'arrete alors proprement, en le signalant (interrupted),
     * et le prochain passage reprend les annonces restantes.
     */
    public function expireDue(int $limit = 200): ExpiryResult
    {
        $expired = 0;
        $skipped = 0;
        foreach ($this->listings->findDueForExpiry($this->clock->now(), $limit) as $listing) {
            try {
                $this->apply($listing, ListingTransition::Expire, null);
                ++$expired;
            } catch (PropertyError) {
                ++$skipped;
                if (!$this->entityManager->isOpen()) {
                    return new ExpiryResult($expired, $skipped, true);
                }
            }
        }

        return new ExpiryResult($expired, $skipped, false);
    }

    /**
     * Champs manquants pour soumettre (regle unique, "au moins un media" comprise) : utilisee par la garde de soumission
     * ET par le controle affiche au proprietaire, pour qu'ils ne divergent jamais.
     *
     * @return list<string>
     */
    public function missingForSubmission(Listing $listing): array
    {
        return ListingCompleteness::missingFields($listing, $this->media->countFor($listing), true);
    }

    private function assertSubmittable(Listing $listing): void
    {
        $listing->refreshFingerprint();

        $missing = $this->missingForSubmission($listing);
        if ([] !== $missing) {
            throw PropertyError::incomplete(...$missing);
        }

        if ([] !== $this->listings->findActiveDuplicatesOf($listing)) {
            throw PropertyError::duplicate();
        }
    }

    private function assertActiveSlotFree(Listing $listing): void
    {
        foreach ($this->listings->findBy(['property' => $listing->getProperty(), 'operation' => $listing->getOperation()]) as $other) {
            if (!$other->getId()->equals($listing->getId()) && $other->getStatus()->occupiesActiveSlot()) {
                throw PropertyError::activeListingExists($listing->getOperation()->value);
            }
        }
    }
}
