<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\UnknownUserTimingSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Oracle temporel au login : une adresse inconnue doit payer UN hachage (meme cout qu'un compte connu),
 * un compte connu n'en paie aucun ici (la verification reelle est faite plus tard par Symfony).
 */
final class UnknownUserTimingSubscriberTest extends TestCase
{
    public function testUnknownUserPaysOneHashAndTheOriginalFailureStillHappensLater(): void
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::once())->method('hash')->willReturn('discarded');
        $subscriber = new UnknownUserTimingSubscriber($this->factoryFor($hasher));

        $passport = new Passport(
            new UserBadge('nobody@example.test', static fn (string $id): User => throw new UserNotFoundException()),
            new PasswordCredentials('whatever'),
        );
        $subscriber->onCheckPassport($this->event($passport));

        // L'exception n'est pas avalee definitivement : le chargeur echoue toujours (message generique en aval).
        $this->expectException(UserNotFoundException::class);
        $passport->getUser();
    }

    public function testKnownUserPaysNoExtraHash(): void
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::never())->method('hash');
        $subscriber = new UnknownUserTimingSubscriber($this->factoryFor($hasher));

        $user = new User('known@example.test', new \DateTimeImmutable());
        $subscriber->onCheckPassport($this->event(new Passport(
            new UserBadge('known@example.test', static fn (string $id): User => $user),
            new PasswordCredentials('whatever'),
        )));
    }

    public function testPassportWithoutPasswordIsIgnored(): void
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::never())->method('hash');
        $subscriber = new UnknownUserTimingSubscriber($this->factoryFor($hasher));

        $subscriber->onCheckPassport($this->event(new SelfValidatingPassport(
            new UserBadge('nobody@example.test', static fn (string $id): User => throw new UserNotFoundException()),
        )));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oversizedPasswords(): iterable
    {
        yield 'long' => [str_repeat('a', 5000)];
    }

    #[DataProvider('oversizedPasswords')]
    public function testHashedTextIsFixedSoOversizedInputCannotChangeTheResponse(string $password): void
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::once())->method('hash')->with(self::callback(static fn (string $plain): bool => \strlen($plain) < 100));
        $subscriber = new UnknownUserTimingSubscriber($this->factoryFor($hasher));

        $subscriber->onCheckPassport($this->event(new Passport(
            new UserBadge('nobody@example.test', static fn (string $id): User => throw new UserNotFoundException()),
            new PasswordCredentials($password),
        )));
    }

    private function factoryFor(PasswordHasherInterface $hasher): PasswordHasherFactoryInterface
    {
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);

        return $factory;
    }

    private function event(Passport $passport): CheckPassportEvent
    {
        return new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport);
    }
}
