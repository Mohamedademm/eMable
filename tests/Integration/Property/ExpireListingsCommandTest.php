<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Infrastructure\Console\ExpireListingsCommand;
use Symfony\Component\Console\Tester\CommandTester;

final class ExpireListingsCommandTest extends PropertyDatabaseTestCase
{
    public function testTheCommandExpiresDueListingsAndRejectsABadLimit(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '10 days' WHERE id = ?", [$listing->getId()->toRfc4122()]);
        $this->em->clear();

        $tester = new CommandTester(new ExpireListingsCommand($this->transitions()));

        self::assertSame(2, $tester->execute(['--limit' => '0']));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 listing(s) expired.', $tester->getDisplay());
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$listing->getId()->toRfc4122()]));
    }

    public function testTheCommandFailsLoudlyWhenTheRunIsInterruptedByALostRace(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $id = $listing->getId()->toRfc4122();
        $this->em->clear();
        $this->em->find(Listing::class, $id);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '10 days', version = version + 1 WHERE id = ?", [$id]);

        $tester = new CommandTester(new ExpireListingsCommand($this->transitions()));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('interrupted', $tester->getDisplay());
        self::assertStringContainsString('1 listing(s) skipped', $tester->getDisplay());
    }
}
