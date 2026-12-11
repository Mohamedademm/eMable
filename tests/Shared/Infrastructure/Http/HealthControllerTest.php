<?php

declare(strict_types=1);

namespace App\Tests\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Http\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HealthControllerTest extends TestCase
{
    public function testReportsDegradedWithoutLeakingDetailsWhenDatabaseIsDown(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willThrowException(
            $this->createStub(ConnectionException::class),
        );

        $response = (new HealthController($connection, new NullLogger()))();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            ['status' => 'degraded', 'db' => 'error'],
            json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }
}
