<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Domain\Invitation;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use PHPUnit\Framework\TestCase;

final class InvitationTest extends TestCase
{
    private \DateTimeImmutable $now;
    private Organization $organization;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00');
        $this->organization = new Organization('Agence A', 'agence-a', $this->now);
    }

    public function testTokenIsNeverStoredInClear(): void
    {
        [$invitation, $token] = $this->issue();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token, '256-bit hex token');
        self::assertNotSame($token, $invitation->getTokenHash());
        self::assertSame(hash('sha256', $token), $invitation->getTokenHash());
        self::assertTrue($invitation->matchesToken($token));
        self::assertFalse($invitation->matchesToken(str_repeat('0', 64)));
    }

    public function testTokensAreUnique(): void
    {
        [, $a] = $this->issue();
        [, $b] = $this->issue();

        self::assertNotSame($a, $b);
    }

    public function testExpiresAfterSevenDays(): void
    {
        [$invitation] = $this->issue();

        self::assertEquals($this->now->modify('+7 days'), $invitation->getExpiresAt());
        self::assertTrue($invitation->isPending($this->now->modify('+7 days -1 second')));
        self::assertFalse($invitation->isPending($this->now->modify('+7 days')));
        self::assertTrue($invitation->isExpired($this->now->modify('+7 days')));
    }

    public function testEmailIsNormalized(): void
    {
        [$invitation] = Invitation::issue($this->organization, '  Bob@Example.TEST ', OrganizationRole::Agent, null, $this->now);

        self::assertSame('bob@example.test', $invitation->getEmail());
    }

    public function testAcceptCreatesMembershipWithInvitedRole(): void
    {
        [$invitation, $token] = $this->issue();
        $bob = new User('BOB@example.test', $this->now);

        $membership = $invitation->accept($token, $bob, $this->now->modify('+1 day'));

        self::assertSame($bob, $membership->getUser());
        self::assertSame($this->organization, $membership->getOrganization());
        self::assertSame(OrganizationRole::Agent, $membership->getRole());
        self::assertFalse($invitation->isPending($this->now->modify('+1 day')));
    }

    public function testAcceptRejectsWrongToken(): void
    {
        [$invitation] = $this->issue();

        $this->expectExceptionObject(IdentityError::invitationInvalidToken());
        $invitation->accept(str_repeat('a', 64), new User('bob@example.test', $this->now), $this->now);
    }

    public function testAcceptRejectsExpiredInvitation(): void
    {
        [$invitation, $token] = $this->issue();

        $this->expectExceptionObject(IdentityError::invitationExpired());
        $invitation->accept($token, new User('bob@example.test', $this->now), $this->now->modify('+8 days'));
    }

    public function testAcceptRejectsOtherEmail(): void
    {
        [$invitation, $token] = $this->issue();

        $this->expectExceptionObject(IdentityError::invitationEmailMismatch());
        $invitation->accept($token, new User('mallory@example.test', $this->now), $this->now);
    }

    public function testCannotBeAcceptedTwice(): void
    {
        [$invitation, $token] = $this->issue();
        $bob = new User('bob@example.test', $this->now);
        $invitation->accept($token, $bob, $this->now);

        $this->expectExceptionObject(IdentityError::invitationAlreadyAccepted());
        $invitation->accept($token, $bob, $this->now);
    }

    public function testRevokedInvitationCannotBeAccepted(): void
    {
        [$invitation, $token] = $this->issue();
        $invitation->revoke($this->now);

        try {
            $invitation->accept($token, new User('bob@example.test', $this->now), $this->now);
            self::fail('IdentityError expected');
        } catch (IdentityError $e) {
            self::assertSame('identity.invitation.revoked', $e->getErrorCode());
        }
    }

    /**
     * @return array{0: Invitation, 1: string}
     */
    private function issue(): array
    {
        return Invitation::issue($this->organization, 'bob@example.test', OrganizationRole::Agent, null, $this->now);
    }
}
