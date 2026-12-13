<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Infrastructure;

use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatusHistory;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Note qu'une annonce, son historique de statut ou un compte est ecrit (L3-c). Il ne vide PAS le cache : le flush se
 * fait souvent dans une transaction englobante (UserAdminService, import...) qui n'est pas encore validee. L'effacement
 * du cache est fait par KpiCommitMiddleware, apres le commit reel (KpiInvalidationState::committed()) ; une annulation
 * abandonne l'intention. Le TTL de 60 s borne de toute facon l'ecart (compteurs alimentes par le journal d'audit).
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class KpiCacheInvalidator
{
    public function __construct(private readonly KpiInvalidationState $state)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->state->isDirty()) {
            return;
        }
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([$unitOfWork->getScheduledEntityInsertions(), $unitOfWork->getScheduledEntityUpdates(), $unitOfWork->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if ($entity instanceof Listing || $entity instanceof ListingStatusHistory || $entity instanceof User) {
                    $this->state->markDirty();

                    return;
                }
            }
        }
    }
}
