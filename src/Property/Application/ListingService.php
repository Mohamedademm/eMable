<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\Clock\ClockInterface;

/**
 * Creation et edition d'une annonce (brouillon). Les changements de STATUT passent par ListingTransitionService.
 * Chaque action : autorisation (Voter) -> domaine -> audit dans la meme transaction.
 */
final class ListingService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ListingRepository $listings,
        private readonly ActorAccess $access,
        private readonly AuditLogger $audit,
        private readonly ReferenceNumbers $references,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Cree un brouillon d'annonce pour un bien. Refuse s'il existe deja une annonce ACTIVE de meme operation
     * pour ce bien (contrainte unique partielle en base, controlee aussi ici pour un message propre).
     *
     * @throws PropertyError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function createDraft(User $actor, Property $property, Operation $operation, string $title, string $description, Price $price): Listing
    {
        $this->access->assertGranted($actor, Permission::ListingCreate->value, $property);

        foreach ($this->listings->findBy(['property' => $property, 'operation' => $operation]) as $existing) {
            if ($existing->getStatus()->occupiesActiveSlot()) {
                throw PropertyError::activeListingExists($operation->value);
            }
        }

        $now = $this->clock->now();

        try {
            $listing = Listing::draft($property, $operation, $this->references->nextListingReference($now), $title, $description, $price, $actor, $now);
            $this->entityManager->persist($listing);
            $this->audit->record('property.listing.created', $actor->getId(), $property->getOrganization()?->getId(), 'listing', $listing->getId()->toRfc4122(), [
                'reference' => $listing->getReference(),
                'operation' => $operation->value,
                'price_mode' => $price->mode->value,
            ]);
            $this->entityManager->flush();

            return $listing;
        } catch (UniqueConstraintViolationException $e) {
            if (ListingRepository::isActiveSlotViolation($e)) {
                throw PropertyError::activeListingExists($operation->value);
            }

            throw $e;
        }
    }

    public function editContent(User $actor, Listing $listing, string $title, string $description): void
    {
        $this->mutate($actor, $listing, 'content', static fn (\DateTimeImmutable $now) => $listing->editContent($title, $description, $now));
    }

    public function changeContact(User $actor, Listing $listing, ?string $name, ?string $phone, ?string $email): void
    {
        $this->mutate($actor, $listing, 'contact', static fn (\DateTimeImmutable $now) => $listing->changeContact($name, $phone, $email, $now));
    }

    /**
     * Change le prix : ligne PriceHistory + audit a chaque changement effectif (rien si le prix est identique).
     */
    public function changePrice(User $actor, Listing $listing, Price $price): bool
    {
        $this->access->assertGranted($actor, Permission::ListingUpdate->value, $listing);

        $previous = $listing->getPrice();
        $now = $this->clock->now();

        // Domaine d'abord (une regle refusee ne ferme pas l'EntityManager), puis un seul flush : prix, historique, audit.
        $entry = $listing->changePrice($price, $actor, $now);
        if (null === $entry) {
            return false;
        }

        try {
            $this->audit->record('property.listing.price_changed', $actor->getId(), $listing->getProperty()->getOrganization()?->getId(), 'listing', $listing->getId()->toRfc4122(), [
                'reference' => $listing->getReference(),
                'from_mode' => $previous->mode->value,
                'from_amount' => $previous->amount(),
                'to_mode' => $price->mode->value,
                'to_amount' => $price->amount(),
                'currency' => $price->currency(),
            ]);
            $this->entityManager->flush();

            return true;
        } catch (OptimisticLockException) {
            throw PropertyError::concurrentModification();
        }
    }

    /**
     * @param callable(\DateTimeImmutable): void $change
     */
    private function mutate(User $actor, Listing $listing, string $aspect, callable $change): void
    {
        $this->access->assertGranted($actor, Permission::ListingUpdate->value, $listing);

        $now = $this->clock->now();
        $change($now);

        try {
            $this->audit->record('property.listing.updated', $actor->getId(), $listing->getProperty()->getOrganization()?->getId(), 'listing', $listing->getId()->toRfc4122(), ['reference' => $listing->getReference(), 'aspect' => $aspect]);
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw PropertyError::concurrentModification();
        }
    }
}
