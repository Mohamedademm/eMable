<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Infrastructure;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * Middleware DBAL (enregistre automatiquement : tag `doctrine.middleware`) qui signale la VALIDATION REELLE d'une
 * transaction : les points de sauvegarde des transactions imbriquees n'appellent jamais commit() du pilote, seule la
 * transaction exterieure le fait. Sert a vider le cache des indicateurs apres le commit, pas avant (L3-c).
 */
final class KpiCommitMiddleware implements Middleware
{
    public function __construct(private readonly KpiInvalidationState $state)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        $state = $this->state;

        return new class($driver, $state) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly KpiInvalidationState $state)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                return new class(parent::connect($params), $this->state) extends AbstractConnectionMiddleware {
                    public function __construct(DriverConnection $connection, private readonly KpiInvalidationState $state)
                    {
                        parent::__construct($connection);
                    }

                    public function commit(): void
                    {
                        parent::commit();
                        $this->state->committed();
                    }

                    public function rollBack(): void
                    {
                        parent::rollBack();
                        $this->state->rolledBack();
                    }
                };
            }
        };
    }
}
