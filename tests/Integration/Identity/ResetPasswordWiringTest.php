<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Infrastructure\Doctrine\Repository\ResetPasswordRequestRepository;
use App\Tests\Integration\DatabaseTestCase;

/**
 * Depot reel du bundle reset-password avec des identifiants UUID (chemin setUserParam 'uuid').
 * Le cablage complet (ResetPasswordHelper) est prouve par les tests fonctionnels de 1.B.
 */
final class ResetPasswordWiringTest extends DatabaseTestCase
{
    public function testRequestRoundTripWithUuidUser(): void
    {
        $user = $this->newUser('reset');
        $other = $this->newUser('other');
        $this->em->flush();

        $repository = self::getContainer()->get(ResetPasswordRequestRepository::class);
        $request = $repository->createResetPasswordRequest($user, $this->now->modify('+1 hour'), 'selector-abc', 'hashed-token-value');
        $repository->persistResetPasswordRequest($request);

        self::assertSame($request, $repository->findResetPasswordRequest('selector-abc'));
        self::assertSame($user->getId()->toRfc4122(), $repository->getUserIdentifier($user));
        self::assertNull($repository->getMostRecentNonExpiredRequestDate($other));

        $repository->removeResetPasswordRequest($request);
        $this->em->clear();
        self::assertNull($repository->findResetPasswordRequest('selector-abc'));
    }

    public function testRejectsForeignUserObjects(): void
    {
        $repository = self::getContainer()->get(ResetPasswordRequestRepository::class);

        $this->expectException(\InvalidArgumentException::class);
        $repository->createResetPasswordRequest(new \stdClass(), $this->now, 's', 'h');
    }
}
