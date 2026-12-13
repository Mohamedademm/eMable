<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Infrastructure\Security\UserChecker;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class UserCheckerTest extends VoterTestCase
{
    public function testPreAuthRevealsNothing(): void
    {
        $user = $this->user('bob');
        $user->closeAndAnonymize($this->now);

        (new UserChecker())->checkPreAuth($user);
        $this->addToAssertionCount(1);
    }

    public function testUnverifiedAccountIsRefusedAfterPassword(): void
    {
        try {
            (new UserChecker())->checkPostAuth($this->user('bob'));
            self::fail('exception expected');
        } catch (CustomUserMessageAccountStatusException $e) {
            self::assertSame(UserChecker::EMAIL_NOT_VERIFIED, $e->getMessageKey());
        }
    }

    public function testClosedAccountIsRefused(): void
    {
        $user = $this->user('bob');
        $user->markVerified($this->now);
        $user->closeAndAnonymize($this->now);

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new UserChecker())->checkPostAuth($user);
    }

    public function testSuspendedAccountIsRefusedAfterPassword(): void
    {
        $user = $this->user('bob');
        $user->markVerified($this->now);
        $user->suspend($this->now);

        try {
            (new UserChecker())->checkPostAuth($user);
            self::fail('exception expected');
        } catch (CustomUserMessageAccountStatusException $e) {
            self::assertSame(UserChecker::ACCOUNT_SUSPENDED, $e->getMessageKey());
        }
    }

    public function testVerifiedOpenAccountPasses(): void
    {
        $user = $this->user('bob');
        $user->markVerified($this->now);

        (new UserChecker())->checkPostAuth($user);
        $this->addToAssertionCount(1);
    }
}
