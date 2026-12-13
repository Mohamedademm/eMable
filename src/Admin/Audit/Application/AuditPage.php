<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

final readonly class AuditPage
{
    /**
     * @param list<AuditEntryView> $entries
     */
    public function __construct(public array $entries, public ?string $nextCursor)
    {
    }
}
