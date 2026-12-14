<?php

declare(strict_types=1);

namespace App\Tests\Integration\Moderation;

use App\Identity\Domain\User;
use App\Notification\Application\QueueDecisionEmail;
use App\Notification\Application\RecordDecisionNotification;
use App\Notification\Application\SendDecisionEmail;
use App\Notification\Domain\Notification;
use App\Property\Application\ActorAccess;
use App\Property\Application\ListingModerationService;
use App\Property\Application\ListingTransitionService;
use App\Property\Domain\Event\ListingDecided;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Shared\Domain\Money\Money;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use App\Tests\Integration\Property\PropertyDatabaseTestCase;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Base des tests du moteur de moderation et des notifications (Lot 3.B), sur la base de TEST (transaction annulee a la fin).
 * File Messenger "async" = transport en memoire (aucun envoi), e-mails = journal du Mailer de test (aucune adresse reelle).
 */
abstract class ModerationDatabaseTestCase extends PropertyDatabaseTestCase
{
    protected User $moderatorB;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moderatorB = $this->newUser('moderator-b');
        $this->moderatorB->grantPlatformRole('ROLE_MODERATOR');
        $this->em->flush();
    }

    /**
     * Annonce complete amenee a $status par le chemin nominal. Le prix change a chaque appel : une meme empreinte
     * (type + lieu + surface + prix) chez un meme proprietaire est refusee comme doublon (L2-h).
     */
    protected function listingIn(ListingStatus $status, ?User $owner = null, ?Property $property = null): Listing
    {
        $owner ??= $this->alice;
        $property ??= $this->createProperty($owner);
        $draft = $this->createDraft($owner, $property, Operation::Sale, Price::fixed(Money::of(250_000_000 + (++$this->sequence * 1_000), 'TND')));

        return $this->bring($draft, $status, $owner);
    }

    protected function submittedListing(?User $owner = null): Listing
    {
        return $this->listingIn(ListingStatus::Submitted, $owner);
    }

    protected function inModerationListing(?User $owner = null): Listing
    {
        return $this->listingIn(ListingStatus::InModeration, $owner);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    protected function asyncTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    /**
     * @return list<SendDecisionEmail>
     */
    protected function queuedDecisionEmails(): array
    {
        $messages = [];
        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SendDecisionEmail) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return list<Notification>
     */
    protected function notificationsOf(User $user): array
    {
        /** @var list<Notification> $found */
        $found = $this->em->getRepository(Notification::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);

        return $found;
    }

    protected function countHistory(Listing $listing, string $transition): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing_status_history WHERE listing_id = ? AND transition = ?', [$listing->getId()->toRfc4122(), $transition]);
    }

    protected function dbStatus(Listing $listing): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$listing->getId()->toRfc4122()]);
    }

    /**
     * Service de moderation cable sur un autre gestionnaire d'entites (meme connexion, donc meme transaction de test)
     * et un repartiteur d'evenements explicite : simule un second processus (course) ou un ecouteur defaillant.
     *
     * @param \Closure(EventDispatcher, EntityManagerInterface): void|null $wire branche les ecouteurs voulus
     */
    protected function moderationOn(EntityManagerInterface $em, ?\Closure $wire = null): ListingModerationService
    {
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        $access = $container->get(ActorAccess::class);
        $listings = $container->get(ListingRepository::class);
        $dispatcher = new EventDispatcher();
        if (null !== $wire) {
            $wire($dispatcher, $em);
        }

        $transitions = new ListingTransitionService(
            $em,
            $listings,
            $access,
            new AuditLogger($em, $clock, $container->get(RequestStack::class)),
            $clock,
            $container->get(ListingMediaRepository::class),
        );

        return new ListingModerationService($transitions, $listings, $access, $em, $dispatcher, $clock, new OrganizationFilterControl($em), $container->get(ListingMediaRepository::class));
    }

    protected function secondEntityManager(): EntityManager
    {
        return new EntityManager($this->connection, $this->em->getConfiguration());
    }

    /**
     * Ecouteurs de production (notification dans la transaction, e-mail apres validation) avec un bus que l'on choisit.
     */
    protected function productionListeners(\Symfony\Component\Messenger\MessageBusInterface $bus): \Closure
    {
        return static function (EventDispatcher $dispatcher, EntityManagerInterface $em) use ($bus): void {
            $dispatcher->addListener(ListingDecided::class, new RecordDecisionNotification($em));
            $dispatcher->addListener(ListingDecided::COMMITTED, new QueueDecisionEmail($bus, new NullLogger(), $em->getRepository(Notification::class), self::getContainer()->get(ClockInterface::class)));
        };
    }
}
