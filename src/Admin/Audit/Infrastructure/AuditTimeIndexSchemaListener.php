<?php

declare(strict_types=1);

namespace App\Admin\Audit\Infrastructure;

use App\Shared\Domain\Audit\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Declare au schema l'index de la pagination du journal (`audit_log (occurred_at, id)`, cree par la migration 3.A) SANS
 * toucher a l'entite AuditLog (module Shared) : sans cette declaration, doctrine:schema:validate le signalerait.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class AuditTimeIndexSchemaListener
{
    public const INDEX = 'idx_audit_log_time';

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $event): void
    {
        if (AuditLog::class !== $event->getClassMetadata()->getName()) {
            return;
        }

        $event->getClassTable()->addIndex(['occurred_at', 'id'], self::INDEX);
    }
}
