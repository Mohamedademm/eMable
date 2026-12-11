<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Doctrine;

use App\Property\Application\ReferenceNumbers;
use Doctrine\DBAL\Connection;

/**
 * Sequences PostgreSQL listing_reference_seq / property_reference_seq (creees par la migration Lot 2).
 * nextval() est atomique et hors transaction : deux creations concurrentes ne recoivent jamais le meme numero.
 */
final class SequenceReferenceNumbers implements ReferenceNumbers
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function nextListingReference(\DateTimeImmutable $now): string
    {
        return $this->format('EM', 'listing_reference_seq', $now);
    }

    public function nextPropertyReference(\DateTimeImmutable $now): string
    {
        return $this->format('EP', 'property_reference_seq', $now);
    }

    private function format(string $prefix, string $sequence, \DateTimeImmutable $now): string
    {
        $value = $this->connection->fetchOne(\sprintf("SELECT nextval('%s')", $sequence));

        return \sprintf('%s-%s-%06d', $prefix, $now->format('Y'), (int) $value);
    }
}
