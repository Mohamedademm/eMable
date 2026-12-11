<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sonde de disponibilite (cahier §12 : observabilite).
 * Ne divulgue ni version, ni message d'erreur, ni configuration.
 */
#[AsController]
final readonly class HealthController
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/health', name: 'app_health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $dbOk = $this->databaseIsUp();

        $response = new JsonResponse(
            ['status' => $dbOk ? 'ok' : 'degraded', 'db' => $dbOk ? 'ok' : 'error'],
            $dbOk ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function databaseIsUp(): bool
    {
        try {
            return 1 === (int) $this->connection->fetchOne('SELECT 1');
        } catch (\Throwable $e) {
            $this->logger->error('Health check: database unreachable', ['exception' => $e]);

            return false;
        }
    }
}
