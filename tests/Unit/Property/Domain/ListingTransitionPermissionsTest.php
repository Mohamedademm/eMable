<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Domain;

use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Property\Domain\ListingTransition as T;
use PHPUnit\Framework\TestCase;

/**
 * Qui peut declencher quelle transition : le contrat entre ListingTransition et RoleCatalog.
 */
final class ListingTransitionPermissionsTest extends TestCase
{
    public function testEveryTransitionNeedsExactlyOnePermissionOfTheListingFamily(): void
    {
        $listingPermissions = [Permission::ListingUpdate, Permission::ListingPublish, Permission::ListingDelete, Permission::ListingModerate];

        foreach (T::cases() as $transition) {
            self::assertContains($transition->requiredPermission(), $listingPermissions, $transition->value);
        }
    }

    public function testModerationTransitionsAreReservedToThePlatformModerator(): void
    {
        $moderation = [T::StartModeration, T::Publish, T::RequestCorrection, T::Reject, T::Suspend, T::Reactivate];

        foreach (T::cases() as $transition) {
            $isModeration = \in_array($transition, $moderation, true);
            self::assertSame($isModeration, Permission::ListingModerate === $transition->requiredPermission(), $transition->value);
        }

        // aucun role d'agence, meme owner, ne porte la moderation
        foreach (OrganizationRole::cases() as $role) {
            self::assertFalse(RoleCatalog::organizationRoleGrants($role, Permission::ListingModerate), $role->value);
        }
        self::assertTrue(RoleCatalog::platformRolesGrant(['ROLE_MODERATOR'], Permission::ListingModerate));
        self::assertFalse(RoleCatalog::platformRolesGrant(['ROLE_SUPPORT'], Permission::ListingModerate));
    }

    public function testAnAgentCanRunTheDailyLifeButNotTheSubmissionNorTheRetirement(): void
    {
        $agent = OrganizationRole::Agent;
        foreach ([T::Reserve, T::ReleaseReservation, T::CancelReservation, T::MarkSold, T::MarkRented] as $transition) {
            self::assertTrue(RoleCatalog::organizationRoleGrants($agent, $transition->requiredPermission()), $transition->value);
        }
        foreach ([T::Submit, T::Resubmit, T::Renew, T::Expire, T::Archive, T::Restore, T::Delete] as $transition) {
            self::assertFalse(RoleCatalog::organizationRoleGrants($agent, $transition->requiredPermission()), $transition->value);
        }
    }

    public function testAManagerCanSubmitAndRetireAndAnAssistantCanDoNothing(): void
    {
        foreach ([T::Submit, T::Resubmit, T::Renew, T::Expire, T::Archive, T::Restore, T::Delete, T::Reserve] as $transition) {
            self::assertTrue(RoleCatalog::organizationRoleGrants(OrganizationRole::Manager, $transition->requiredPermission()), 'manager / '.$transition->value);
            self::assertFalse(RoleCatalog::organizationRoleGrants(OrganizationRole::Assistant, $transition->requiredPermission()), 'assistant / '.$transition->value);
        }
    }

    public function testOnlyAutomaticControlAndExpiryRunWithoutAnActor(): void
    {
        $system = array_filter(T::cases(), static fn (T $t): bool => $t->isSystemAllowed());

        self::assertEqualsCanonicalizing([T::StartModeration, T::Expire], array_values($system));
    }

    public function testUnfavourableDecisionsAndSubmissionsAreFlagged(): void
    {
        self::assertEqualsCanonicalizing([T::RequestCorrection, T::Reject, T::Suspend], array_values(array_filter(T::cases(), static fn (T $t): bool => $t->requiresReason())));
        self::assertEqualsCanonicalizing([T::Submit, T::Resubmit, T::Renew], array_values(array_filter(T::cases(), static fn (T $t): bool => $t->isSubmission())));
    }

    public function testAuditActionsAreWellFormedAndUnique(): void
    {
        $actions = array_map(static fn (T $t): string => $t->auditAction(), T::cases());

        self::assertSame($actions, array_unique($actions));
        foreach ($actions as $action) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D', $action);
            self::assertLessThanOrEqual(100, \strlen($action));
        }
    }
}
