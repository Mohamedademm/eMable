<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\Membership;
use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Event\ListingDecided;
use App\Property\Domain\Event\ListingDecision;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingCompleteness;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Moteur de moderation (cahier §5.4, plan Lot 3 L3-a/L3-b/L3-d) : SEULE porte d'ecriture de l'ecran de moderation.
 * Chaque decision passe par ListingTransitionService (garde de l'etat + Voter listing.moderate + historique + audit) et :
 *
 * - refuse la moderation de SA propre annonce (garde de domaine, avant meme le Voter : erreur metier lisible) ;
 * - refuse une decision prise sur une version perimee de l'annonce : le jeton de version affiche au moderateur est
 *   OBLIGATOIRE pour toute action (prise en charge comprise), jamais optionnel (L3-b) ;
 * - refuse de PUBLIER une annonce incomplete (meme regle que la soumission, photo comprise : ListingCompleteness) : une
 *   annonce qui perd sa photo ou son contact apres la soumission ne devient jamais publique (property.listing.incomplete) ;
 * - controle le motif (obligatoire pour rejet / correction / suspension : 10 a 2 000 caracteres, texte brut, sans lien externe,
 *   meme detection que la completude des annonces) ;
 * - emet ListingDecided DANS la transaction de la decision (notification in-app ecrite avec elle, e-mail mis en file APRES
 *   la validation par un ecouteur qui ne peut plus defaire la decision) ; destinataire : le proprietaire nominal s'il a
 *   encore acces a l'annonce, sinon les membres de l'agence qui peuvent la modifier.
 *
 * Prise en charge concurrente : le verrou optimiste (colonne version) fait perdre le second moderateur
 * (PropertyError property.listing.concurrent_modification), jamais deux decisions sur la meme annonce.
 *
 * Erreur metier != erreur d'infrastructure : les gardes (permission, etat de depart, version, motif) sont evaluees AVANT
 * toute ecriture et HORS transaction, comme dans ListingTransitionService ; un refus metier ne ferme donc jamais
 * l'EntityManager (le worker ou la requete peut enchainer). Seules l'ecriture (decision + notifications) est transactionnelle.
 */
final class ListingModerationService
{
    /** Code (message de l'AccessDeniedException) du refus "moderer sa propre annonce". */
    public const OWN_LISTING = 'property.moderation.own_listing';
    public const REASON_MIN = 10;
    public const QUEUE_PER_PAGE = 25;
    public const QUEUE_STATUSES = [ListingStatus::Submitted, ListingStatus::InModeration];
    public const QUEUE_SORT_OLDEST = 'oldest';
    public const QUEUE_SORT_NEWEST = 'newest';

    /** Controles bidirectionnels (U+202A-202E, U+2066-2069) : masquent ou inversent le texte affiche. */
    private const BIDI_CONTROLS = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function __construct(
        private readonly ListingTransitionService $transitions,
        private readonly ListingRepository $listings,
        private readonly ActorAccess $access,
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
        private readonly OrganizationFilterControl $filterControl,
        private readonly ListingMediaRepository $media,
    ) {
    }

    /**
     * File de moderation (soumises et en cours de controle, les plus anciennes d'abord), reservee aux moderateurs.
     * Version sans filtre ni pagination (100 annonces au plus) ; l'ecran utilise queuePage().
     *
     * @return list<Listing>
     *
     * @throws AccessDeniedException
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
     * File paginee EN SQL (L3-b) : jamais de brouillon, de supprimee ni d'annonce a un autre etat ; jamais les annonces
     * que le moderateur gere lui-meme (proprietaire d'un bien de particulier, ou membre de l'agence du bien) ;
     * chaque annonce de la page est de plus re-verifiee par le Voter.
     *
     * Filtres reconnus (valeur inconnue ou invalide = filtre ignore, jamais interpolee en SQL) :
     *  - status : "submitted" | "in_moderation" ;
     *  - type / city : code de type de bien / de ville ;
     *  - older_than_days : anciennete minimale de la soumission, en jours ;
     *  - sort : "oldest" (defaut) | "newest".
     *
     * @param array{status?: string, type?: string, city?: string, older_than_days?: int|string, sort?: string} $filters
     *
     * @return array{items: list<Listing>, total: int, page: int, pages: int, per_page: int}
     *
     * @throws AccessDeniedException
     */
    public function queuePage(User $moderator, array $filters = [], int $page = 1, int $perPage = self::QUEUE_PER_PAGE): array
    {
        $this->access->assertGranted($moderator, Permission::ListingModerate->value);
        $perPage = max(1, min($perPage, 100));

        $total = (int) $this->queueQuery($moderator, $filters)->select('COUNT(l.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));

        $direction = self::QUEUE_SORT_NEWEST === ($filters['sort'] ?? null) ? 'DESC' : 'ASC';

        /** @var list<Listing> $rows */
        $rows = $this->queueQuery($moderator, $filters)
            ->select('l', 'p', 't', 'c')
            // Egalite de date de soumission : l'identifiant (UUID v7, chronologique) departage DANS LE MEME SENS, sinon
            // « plus recentes d'abord » melangerait les annonces soumises a la meme seconde.
            ->orderBy('l.submittedAt', $direction)
            ->addOrderBy('l.id', $direction)
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        $items = array_values(array_filter(
            $rows,
            fn (Listing $listing): bool => $this->access->isGranted($moderator, Permission::ListingModerate->value, $listing),
        ));

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
    }

    /**
     * Controle automatique a la reception : prend en charge une annonce soumise (acteur systeme).
     */
    public function intake(Listing $listing): void
    {
        $this->transitions->apply($listing, ListingTransition::StartModeration, null);
    }

    /**
     * "Prendre en charge" (L3-b) : transition start_moderation par un moderateur, avec verrou optimiste.
     * Deux moderateurs ne prennent jamais la meme annonce : le second recoit property.listing.concurrent_modification.
     */
    public function takeOver(Listing $listing, User $moderator, int $expectedVersion): void
    {
        $this->guard($listing, $moderator, $expectedVersion);
        if (ListingStatus::InModeration === $listing->getStatus()) {
            // Deja prise en charge (par un autre moderateur, ou par le controle automatique) : meme message que la course perdue.
            throw PropertyError::concurrentModification();
        }

        $this->transitions->apply($listing, ListingTransition::StartModeration, $moderator);
    }

    public function publish(Listing $listing, User $moderator, int $expectedVersion): void
    {
        $this->decide($listing, $moderator, ListingTransition::Publish, null, $expectedVersion);
    }

    public function requestCorrection(Listing $listing, User $moderator, string $reason, int $expectedVersion): void
    {
        $this->decide($listing, $moderator, ListingTransition::RequestCorrection, $reason, $expectedVersion);
    }

    public function reject(Listing $listing, User $moderator, string $reason, int $expectedVersion): void
    {
        $this->decide($listing, $moderator, ListingTransition::Reject, $reason, $expectedVersion);
    }

    public function suspend(Listing $listing, User $moderator, string $reason, int $expectedVersion): void
    {
        $this->decide($listing, $moderator, ListingTransition::Suspend, $reason, $expectedVersion);
    }

    public function reactivate(Listing $listing, User $moderator, int $expectedVersion): void
    {
        $this->decide($listing, $moderator, ListingTransition::Reactivate, null, $expectedVersion);
    }

    /**
     * Gardes communes a toute action d'un moderateur : permission de plateforme (sans sujet), conflit d'interets,
     * version affichee encore a jour. Le Voter listing.moderate est re-verifie par ListingTransitionService.
     *
     * @throws AccessDeniedException
     * @throws PropertyError
     */
    private function guard(Listing $listing, User $moderator, int $expectedVersion): void
    {
        $this->access->assertGranted($moderator, Permission::ListingModerate->value);

        // Garde de DOMAINE (L3-b) : le moderateur ne modere jamais une annonce qu'il gere (meme regle que le Voter, mais
        // portee ici pour que la regle vive dans le moteur ; AccessDeniedException dont le message est le code stable OWN_LISTING).
        if ($this->access->isGranted($moderator, Permission::ListingView->value, $listing->getProperty())) {
            $denied = new AccessDeniedException(self::OWN_LISTING);
            $denied->setAttributes([Permission::ListingModerate->value]);
            $denied->setSubject($listing);

            throw $denied;
        }

        if ($expectedVersion !== $listing->getVersion()) {
            throw PropertyError::concurrentModification();
        }
    }

    private function decide(Listing $listing, User $moderator, ListingTransition $transition, ?string $reason, int $expectedVersion): void
    {
        $this->guard($listing, $moderator, $expectedVersion);
        if ($transition->requiresReason()) {
            $this->assertReason($reason, $transition);
        }

        // Gardes METIER d'abord, hors transaction et avant toute ecriture : un refus (permission, etat de depart) est une
        // exception ordinaire qui laisse l'EntityManager ouvert. wrapInTransaction() le fermerait sur CETTE exception.
        $this->access->assertGranted($moderator, $transition->requiredPermission()->value, $listing);
        if (!\in_array($listing->getStatus(), $transition->sources(), true)) {
            throw PropertyError::transitionForbidden($listing->getStatus()->value, $transition->value);
        }
        if (ListingTransition::Publish === $transition) {
            $this->assertPublishable($listing);
        }

        $decision = ListingDecision::fromTransition($transition);
        $recipientIds = null === $decision ? [] : $this->recipientIds($listing);

        // Une seule transaction (connexion) : etat + historique + audit (ListingTransitionService, qui rejoue ses gardes puis
        // fait son flush) PUIS les ecouteurs de ListingDecided (notification in-app) et leur flush. Seule une erreur
        // d'ECRITURE (perdant d'une course, base) arrive ici : l'etat memoire est alors incertain, on annule tout et on ferme.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $event = null;
        try {
            $this->transitions->apply($listing, $transition, $moderator, $reason);

            if (null !== $decision) {
                $event = new ListingDecided(
                    $listing->getId()->toRfc4122(),
                    $listing->getReference(),
                    $decision,
                    $recipientIds,
                    $moderator->getId()->toRfc4122(),
                    $decision->carriesReason() ? $listing->getModerationReason() : null,
                    $this->clock->now(),
                );
                $this->events->dispatch($event);
                $this->entityManager->flush();
            }
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->entityManager->close();

            throw $e;
        }

        // Decision VALIDEE : l'e-mail est mis en file apres coup (un ecouteur d'ici ne peut plus la defaire).
        if ($event instanceof ListingDecided) {
            $this->events->dispatch($event, ListingDecided::COMMITTED);
        }
    }

    /**
     * Completude exigee pour publier : celle de la soumission (au moins une photo comprise), recalculee sur l'etat ACTUEL.
     *
     * @throws PropertyError property.listing.incomplete (champs manquants en parametre)
     */
    private function assertPublishable(Listing $listing): void
    {
        $missing = ListingCompleteness::missingFields($listing, $this->media->countFor($listing), true);
        if ([] !== $missing) {
            throw PropertyError::incomplete(...$missing);
        }
    }

    /**
     * Qui prevenir : le proprietaire NOMINAL du bien s'il y a encore acces (meme regle que le Voter : un ancien membre
     * d'agence n'a plus aucun droit, un compte ferme non plus) ; sinon les membres de l'agence qui peuvent modifier
     * l'annonce (listing.update). Bien de particulier dont le proprietaire est ferme : personne.
     *
     * @return list<string>
     */
    private function recipientIds(Listing $listing): array
    {
        $property = $listing->getProperty();
        $owner = $property->getOwner();
        if ($this->access->isGranted($owner, Permission::ListingView->value, $property)) {
            return [$owner->getId()->toRfc4122()];
        }

        $organization = $property->getOrganization();
        if (null === $organization) {
            return [];
        }

        // Lecture des membres de l'agence DU BIEN, hors filtre d'organisation : le moderateur est une personne de la
        // plateforme (son organisation active, si elle existe, n'est pas celle du bien). L'autorisation est celle de la
        // decision (listing.moderate) ; chaque membre retenu est re-verifie par le Voter du bien.
        /** @var list<Membership> $memberships */
        $memberships = $this->filterControl->withoutFilter(fn (): array => $this->entityManager->createQueryBuilder()
            ->select('m', 'u')
            ->from(Membership::class, 'm')
            ->join('m.user', 'u')
            ->andWhere('m.organization = :organization')
            ->setParameter('organization', $organization->getId(), 'uuid')
            ->orderBy('m.joinedAt', 'ASC')
            ->getQuery()
            ->getResult());

        $ids = [];
        foreach ($memberships as $membership) {
            $member = $membership->getUser();
            if ($this->access->isGranted($member, Permission::ListingUpdate->value, $property)) {
                $ids[] = $member->getId()->toRfc4122();
            }
        }

        return $ids;
    }

    /**
     * @throws PropertyError
     */
    private function assertReason(?string $reason, ListingTransition $transition): void
    {
        $reason = null === $reason ? '' : trim($reason);
        if ('' === $reason) {
            throw PropertyError::reasonRequired($transition->value);
        }
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > Listing::REASON_MAX) {
            throw new PropertyError('property.moderation.reason_length', \sprintf('The reason must be %d to %d characters long.', self::REASON_MIN, Listing::REASON_MAX), ['min' => self::REASON_MIN, 'max' => Listing::REASON_MAX]);
        }

        // Meme detection que la completude des annonces (NFKC, caracteres invisibles, raccourcisseurs, TLD) PLUS les domaines nus.
        if (ListingCompleteness::containsExternalLink($reason, true) || 1 === preg_match(self::BIDI_CONTROLS, $reason)) {
            throw new PropertyError('property.moderation.reason_links', 'The reason cannot contain a link or a bidirectional control character.');
        }
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function queueQuery(User $moderator, array $filters): QueryBuilder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(Listing::class, 'l')
            ->join('l.property', 'p')
            ->join('p.type', 't')
            ->join('p.city', 'c')
            ->andWhere('l.status IN (:queue_statuses)')
            ->setParameter('queue_statuses', array_map(static fn (ListingStatus $s): string => $s->value, self::QUEUE_STATUSES))
            // Conflit d'interets : jamais ses propres annonces (bien de particulier dont on est proprietaire, bien d'une agence dont on est membre).
            ->andWhere('NOT (p.organization IS NULL AND p.owner = :queue_me)')
            ->andWhere(\sprintf('NOT EXISTS (SELECT 1 FROM %s m WHERE m.user = :queue_me AND m.organization = p.organization)', Membership::class))
            ->setParameter('queue_me', $moderator->getId(), 'uuid');

        $status = isset($filters['status']) && \is_string($filters['status']) ? ListingStatus::tryFrom($filters['status']) : null;
        if (null !== $status && \in_array($status, self::QUEUE_STATUSES, true)) {
            $qb->andWhere('l.status = :queue_status')->setParameter('queue_status', $status->value);
        }
        if (isset($filters['type']) && \is_string($filters['type']) && '' !== $filters['type']) {
            $qb->andWhere('t.code = :queue_type')->setParameter('queue_type', $filters['type']);
        }
        if (isset($filters['city']) && \is_string($filters['city']) && '' !== $filters['city']) {
            $qb->andWhere('c.code = :queue_city')->setParameter('queue_city', $filters['city']);
        }
        if (isset($filters['older_than_days'])) {
            $days = filter_var($filters['older_than_days'], \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if (false !== $days) {
                $qb->andWhere('l.submittedAt <= :queue_before')->setParameter('queue_before', $this->clock->now()->modify(\sprintf('-%d days', $days)));
            }
        }

        return $qb;
    }
}
