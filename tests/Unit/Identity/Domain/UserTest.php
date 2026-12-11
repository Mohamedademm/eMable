<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Domain\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00');
    }

    public function testEmailIsNormalizedForCaseInsensitiveUniqueness(): void
    {
        self::assertSame('alice@example.test', (new User('  Alice@EXAMPLE.test ', $this->now))->getEmail());
    }

    public function testInvalidEmailIsRejected(): void
    {
        $this->expectException(IdentityError::class);
        new User('not-an-email', $this->now);
    }

    public function testRolesAlwaysContainRoleUserAndOnlyKnownPlatformRoles(): void
    {
        $user = new User('alice@example.test', $this->now);
        self::assertSame(['ROLE_USER'], $user->getRoles());

        $user->grantPlatformRole('ROLE_ADMIN');
        $user->grantPlatformRole('ROLE_ADMIN');
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertTrue($user->requiresMfa());

        $this->expectException(IdentityError::class);
        $user->grantPlatformRole('ROLE_GOD');
    }

    public function testTotpIsActiveOnlyAfterConfirmation(): void
    {
        $user = new User('alice@example.test', $this->now);
        $user->startTotpEnrollment('JBSWY3DPEHPK3PXP');

        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertTrue($user->hasPendingTotpEnrollment());

        $user->confirmTotp($this->now);
        self::assertTrue($user->isTotpAuthenticationEnabled());
        self::assertSame('JBSWY3DPEHPK3PXP', $user->getTotpAuthenticationConfiguration()?->getSecret());
    }

    public function testBackupCodesAreHashedAndSingleUse(): void
    {
        $user = new User('alice@example.test', $this->now);
        $codes = $user->regenerateBackupCodes();

        self::assertCount(User::BACKUP_CODE_COUNT, $codes);
        self::assertCount(User::BACKUP_CODE_COUNT, array_unique($codes));
        self::assertMatchesRegularExpression('/^[a-f0-9]{4}(-[a-f0-9]{4}){3}$/', $codes[0]);
        self::assertStringNotContainsString(str_replace('-', '', $codes[0]), serialize($user), 'clear code must not be stored');

        self::assertTrue($user->isBackupCode(strtoupper($codes[0])), 'case/dash insensitive');
        self::assertFalse($user->isBackupCode('0000-0000-0000-0000'));

        $user->invalidateBackupCode($codes[0]);
        self::assertFalse($user->isBackupCode($codes[0]));
        self::assertSame(User::BACKUP_CODE_COUNT - 1, $user->countBackupCodes());
    }

    public function testSessionSerializationNeverContainsPasswordHash(): void
    {
        $user = new User('alice@example.test', $this->now);
        $user->setPassword('$2y$04$abcdefghijklmnopqrstuuJ7Q1pZ8f3Yb7m8wq4Jt9Zq1s3G6hT8a');

        $serialized = serialize($user);

        self::assertStringNotContainsString('$2y$04$', $serialized);
        self::assertStringContainsString(hash('crc32c', '$2y$04$abcdefghijklmnopqrstuuJ7Q1pZ8f3Yb7m8wq4Jt9Zq1s3G6hT8a'), $serialized);
    }

    public function testEmailChangeRequiresConfirmation(): void
    {
        $user = new User('alice@example.test', $this->now);
        $user->requestEmailChange('Alice.New@example.test');

        self::assertSame('alice@example.test', $user->getEmail());

        $user->confirmEmailChange($this->now);
        self::assertSame('alice.new@example.test', $user->getEmail());
        self::assertNull($user->getPendingEmail());
    }

    public function testCloseAnonymizesPersonalData(): void
    {
        $user = new User('alice@example.test', $this->now);
        $user->setPassword('hash');
        $user->rename('Alice');
        $user->grantPlatformRole('ROLE_ADMIN');
        $user->startTotpEnrollment('JBSWY3DPEHPK3PXP');
        $user->regenerateBackupCodes();

        $user->closeAndAnonymize($this->now);

        self::assertTrue($user->isClosed());
        self::assertStringNotContainsString('alice', $user->getEmail());
        self::assertStringEndsWith('@anonymized.invalid', $user->getEmail());
        self::assertNull($user->getPassword());
        self::assertNull($user->getDisplayName());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertNull($user->getTotpAuthenticationConfiguration());
        self::assertSame(0, $user->countBackupCodes());

        $this->expectExceptionObject(IdentityError::accountClosed());
        $user->setPassword('new-hash');
    }

    public function testUnsupportedLocaleIsRejected(): void
    {
        $user = new User('alice@example.test', $this->now);
        $user->changeLocale('ar');
        self::assertSame('ar', $user->getLocale());

        $this->expectException(IdentityError::class);
        $user->changeLocale('de');
    }
}
