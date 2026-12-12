<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Property\Application\ListingModerationService;
use App\Property\Application\ListingService;
use App\Property\Application\ListingTransitionService;
use App\Property\Application\PropertyService;
use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Shared\Domain\Money\Money;
use App\Tests\Integration\DatabaseTestCase;

/**
 * Base des tests du catalogue sur la base de TEST (transaction annulee a la fin).
 * Les referentiels (24 gouvernorats, types, equipements) viennent de la migration Lot 2.
 *
 * Acteurs usuels : particulier A et B, agence A (owner/manager/agent/assistant), agence B (manager), moderateur.
 */
abstract class PropertyDatabaseTestCase extends DatabaseTestCase
{
    protected User $alice;
    protected User $bob;
    protected User $moderator;
    protected Organization $agencyA;
    protected Organization $agencyB;
    protected User $aOwner;
    protected User $aManager;
    protected User $aAgent;
    protected User $aAssistant;
    protected User $bManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->newUser('alice');
        $this->bob = $this->newUser('bob');
        $this->moderator = $this->newUser('moderator');
        $this->moderator->grantPlatformRole('ROLE_MODERATOR');

        $this->agencyA = $this->newOrganization('agence-a');
        $this->agencyB = $this->newOrganization('agence-b');
        $this->aOwner = $this->newUser('a-owner');
        $this->aManager = $this->newUser('a-manager');
        $this->aAgent = $this->newUser('a-agent');
        $this->aAssistant = $this->newUser('a-assistant');
        $this->bManager = $this->newUser('b-manager');
        $this->newMembership($this->aOwner, $this->agencyA, OrganizationRole::Owner);
        $this->newMembership($this->aManager, $this->agencyA, OrganizationRole::Manager);
        $this->newMembership($this->aAgent, $this->agencyA, OrganizationRole::Agent);
        $this->newMembership($this->aAssistant, $this->agencyA, OrganizationRole::Assistant);
        $this->newMembership($this->bManager, $this->agencyB, OrganizationRole::Manager);
        $this->em->flush();
    }

    protected function type(string $code = 'apartment'): PropertyType
    {
        return $this->reference(PropertyType::class, $code);
    }

    protected function city(string $code = 'tunis-ville'): City
    {
        return $this->reference(City::class, $code);
    }

    protected function district(string $code = 'tunis-lac-1'): District
    {
        return $this->reference(District::class, $code);
    }

    protected function amenity(string $code = 'parking'): Amenity
    {
        return $this->reference(Amenity::class, $code);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function reference(string $class, string $code): object
    {
        $entity = $this->em->getRepository($class)->findOneBy(['code' => $code]);
        self::assertNotNull($entity, \sprintf('Reference data %s "%s" is missing: run the Lot 2 migration on the test database.', $class, $code));

        return $entity;
    }

    protected function properties(): PropertyService
    {
        return self::getContainer()->get(PropertyService::class);
    }

    protected function listings(): ListingService
    {
        return self::getContainer()->get(ListingService::class);
    }

    protected function transitions(): ListingTransitionService
    {
        return self::getContainer()->get(ListingTransitionService::class);
    }

    protected function moderation(): ListingModerationService
    {
        return self::getContainer()->get(ListingModerationService::class);
    }

    /**
     * Bien COMPLET (surface, pieces) cree par $actor via le service (autorisation + audit).
     */
    protected function createProperty(User $actor, ?Organization $organization = null, ?City $city = null, ?District $district = null, ?PropertyType $type = null): Property
    {
        $property = $this->properties()->create($actor, $organization, $type ?? $this->type(), $city ?? $this->city(), $district);
        $this->properties()->changeDetails($actor, $property, new PropertyDetails(livingArea: 90, rooms: 3, bedrooms: 2, bathrooms: 1));

        return $property;
    }

    /**
     * Brouillon COMPLET (titre, description, contact) pret a etre soumis.
     */
    protected function createDraft(User $actor, Property $property, Operation $operation = Operation::Sale, ?Price $price = null, bool $withPhoto = true): Listing
    {
        $price ??= Operation::Rent === $operation
            ? Price::fixed(Money::of(900_000, 'TND'), \App\Property\Domain\RentPeriod::Month)
            : Price::fixed(Money::of(250_000_000, 'TND'));
        $listing = $this->listings()->createDraft(
            $actor,
            $property,
            $operation,
            'Bel appartement lumineux a Tunis',
            'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.',
            $price,
        );
        $this->listings()->changeContact($actor, $listing, 'Contact Test', '+21620123456', null);
        if ($withPhoto) {
            // Regle metier : au moins une photo pour soumettre (ListingTransitionService).
            $this->em->persist(\App\Property\Media\Domain\ListingMedia::create($listing, 'ab/'.bin2hex(random_bytes(16)), 'image/jpeg', 800, 600, 1000, 0, true, null, new \DateTimeImmutable()));
            $this->em->flush();
        }

        return $listing;
    }

    /**
     * Amene l'annonce a $status par le CHEMIN NOMINAL, via le service (chaque etape est autorisee et auditee).
     */
    protected function bring(Listing $listing, ListingStatus $status, User $owner): Listing
    {
        $paths = [
            ListingStatus::Draft->value => [],
            ListingStatus::Submitted->value => [[ListingTransition::Submit, 'owner']],
            ListingStatus::InModeration->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system']],
            ListingStatus::NeedsCorrection->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::RequestCorrection, 'moderator']],
            ListingStatus::Rejected->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Reject, 'moderator']],
            ListingStatus::Published->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator']],
            ListingStatus::Reserved->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::Reserve, 'owner']],
            ListingStatus::Sold->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::MarkSold, 'owner']],
            ListingStatus::Rented->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::MarkRented, 'owner']],
            ListingStatus::Suspended->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::Suspend, 'moderator']],
            ListingStatus::Expired->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::Expire, 'owner']],
            ListingStatus::Archived->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::Archive, 'owner']],
            ListingStatus::Cancelled->value => [[ListingTransition::Submit, 'owner'], [ListingTransition::StartModeration, 'system'], [ListingTransition::Publish, 'moderator'], [ListingTransition::Reserve, 'owner'], [ListingTransition::CancelReservation, 'owner']],
            ListingStatus::Deleted->value => [[ListingTransition::Delete, 'owner']],
        ];

        foreach ($paths[$status->value] as [$transition, $who]) {
            $actor = match ($who) {
                'system' => null,
                'moderator' => $this->moderator,
                default => $owner,
            };
            $this->transitions()->apply($listing, $transition, $actor, $transition->requiresReason() ? 'Motif de test' : null);
        }

        return $listing;
    }

    /**
     * Execute $statement et renvoie la violation SQL qu'il provoque (point de sauvegarde : une erreur SQL
     * abandonne sinon toute la transaction du test). Echoue si la base accepte l'instruction.
     */
    protected function violation(callable $statement): \Doctrine\DBAL\Exception\DriverException
    {
        $this->connection->beginTransaction();
        $violation = null;
        try {
            $statement();
        } catch (\Doctrine\DBAL\Exception\DriverException $e) {
            $violation = $e;
        } finally {
            $this->connection->rollBack();
        }

        self::assertNotNull($violation, 'The database should have refused this statement.');

        return $violation;
    }

    protected function countAudit(string $action, Listing $listing): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE action = ? AND subject_id = ?',
            [$action, $listing->getId()->toRfc4122()],
        );
    }

    protected function countRows(string $table, string $column, string $id): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $table, $column), [$id]);
    }
}
