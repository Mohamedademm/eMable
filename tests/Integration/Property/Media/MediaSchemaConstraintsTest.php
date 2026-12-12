<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property\Media;

use App\Property\Media\Domain\MediaPolicy;
use Symfony\Component\Uid\Uuid;

/**
 * Garanties de la BASE (domaine contourne : SQL direct) : types, tailles, dimensions, positions, cles,
 * une seule photo principale, 20 photos au plus par annonce.
 */
final class MediaSchemaConstraintsTest extends MediaDatabaseTestCase
{
    public function testTypeSizeDimensionsPositionAndKeyAreCheckedByTheDatabase(): void
    {
        $listing = $this->draft();

        foreach ([
            'listing_media_mime_valid' => [['mime_type' => 'image/gif'], ['mime_type' => 'application/x-php'], ['mime_type' => 'text/html']],
            'listing_media_size_valid' => [['size_bytes' => 0], ['size_bytes' => -1], ['size_bytes' => MediaPolicy::MAX_BYTES + 1]],
            'listing_media_dimensions_valid' => [['width' => 0], ['height' => 0], ['width' => 10_001], ['height' => 10_001]],
            'listing_media_position_valid' => [['position' => -1], ['position' => 20]],
            'listing_media_file_key_valid' => [['file_key' => '../../etc/passwd'], ['file_key' => 'ab/NOT-HEX'], ['file_key' => "ab/0123456789abcdef0123456789abcdef\n"], ['file_key' => 'ab/0123456789abcdef0123456789abcdef.php']],
        ] as $constraint => $variants) {
            foreach ($variants as $override) {
                $violation = $this->violation(fn () => $this->insert($listing->getId()->toRfc4122(), $override));
                self::assertSame('23514', $violation->getSQLState(), $constraint.' '.json_encode($override));
                self::assertStringContainsString($constraint, $violation->getMessage(), json_encode($override, \JSON_THROW_ON_ERROR));
            }
        }

        $this->insert($listing->getId()->toRfc4122(), ['width' => 10_000, 'height' => 1, 'size_bytes' => MediaPolicy::MAX_BYTES, 'position' => 19]);
        self::assertSame(1, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()), 'values exactly at the limits are accepted');
    }

    public function testOnePhotoPerFileKeyAndOnePrimaryPerListing(): void
    {
        $listing = $this->draft();
        $id = $listing->getId()->toRfc4122();
        $this->insert($id, ['file_key' => 'aa/'.str_repeat('1', 32), 'is_primary' => 'true']);

        $violation = $this->violation(fn () => $this->insert($id, ['file_key' => 'aa/'.str_repeat('1', 32), 'is_primary' => 'false']));
        self::assertSame('23505', $violation->getSQLState());
        self::assertStringContainsString('uniq_listing_media_file', $violation->getMessage());

        $violation = $this->violation(fn () => $this->insert($id, ['file_key' => 'bb/'.str_repeat('2', 32), 'is_primary' => 'true']));
        self::assertSame('23505', $violation->getSQLState());
        self::assertStringContainsString('uniq_listing_media_primary', $violation->getMessage());

        // Plusieurs photos non principales : permis. Une principale par ANNONCE : une autre annonce a la sienne.
        $this->insert($id, ['file_key' => 'cc/'.str_repeat('3', 32), 'is_primary' => 'false', 'position' => 1]);
        $other = $this->draft($this->bob);
        $this->insert($other->getId()->toRfc4122(), ['file_key' => 'dd/'.str_repeat('4', 32), 'is_primary' => 'true']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing_media WHERE is_primary'));
    }

    public function testTheTwentyFirstPhotoIsRefusedByATriggerWhateverTheApplicationDoes(): void
    {
        $listing = $this->draft();
        $id = $listing->getId()->toRfc4122();
        for ($i = 0; $i < 20; ++$i) {
            $this->insert($id, ['file_key' => \sprintf('%02x/%032x', $i, $i), 'position' => $i, 'is_primary' => 0 === $i ? 'true' : 'false']);
        }
        self::assertSame(20, $this->countRows('listing_media', 'listing_id', $id));

        $violation = $this->violation(fn () => $this->insert($id, ['file_key' => 'ff/'.str_repeat('f', 32), 'position' => 0, 'is_primary' => 'false']));

        self::assertSame('23514', $violation->getSQLState());
        self::assertStringContainsString('listing_media_limit', $violation->getMessage());
        self::assertSame(20, $this->countRows('listing_media', 'listing_id', $id));

        // Une autre annonce garde son propre quota.
        $other = $this->draft($this->bob);
        $this->insert($other->getId()->toRfc4122(), ['file_key' => 'ee/'.str_repeat('e', 32)]);
        self::assertSame(1, $this->countRows('listing_media', 'listing_id', $other->getId()->toRfc4122()));
    }

    public function testAPhotoNeedsAnExistingListingAndBlocksItsHardDeletion(): void
    {
        $listing = $this->draft();
        $violation = $this->violation(fn () => $this->insert(Uuid::v7()->toRfc4122(), []));
        self::assertSame('23503', $violation->getSQLState(), 'foreign key to listing');

        $this->insert($listing->getId()->toRfc4122(), []);
        $violation = $this->violation(fn () => $this->connection->executeStatement('DELETE FROM listing WHERE id = ?', [$listing->getId()->toRfc4122()]));
        self::assertSame('23503', $violation->getSQLState(), 'RESTRICT: a listing with photos is never hard-deleted by accident');
    }

    public function testTheHandWrittenDatabaseObjectsExist(): void
    {
        // Les objets crees a la main (hors Doctrine) existent bien : une migration qui les oublierait serait rouge ici.
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_trigger WHERE tgname = 'listing_media_limit' AND NOT tgisinternal"));
        self::assertSame(5, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'listing_media'::regclass AND contype = 'c'"));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_indexes WHERE tablename = 'listing_media' AND indexname = 'uniq_listing_media_primary' AND indexdef LIKE '%WHERE is_primary%'"));
    }

    /**
     * @param array<string, scalar> $override
     */
    private function insert(string $listingId, array $override): void
    {
        static $counter = 0;
        ++$counter;
        $row = $override + [
            'id' => Uuid::v7()->toRfc4122(),
            'listing_id' => $listingId,
            'file_key' => \sprintf('%02x/%032x', $counter % 256, $counter + 1_000_000),
            'mime_type' => 'image/jpeg',
            'width' => 100,
            'height' => 50,
            'size_bytes' => 1234,
            'position' => 0,
            'is_primary' => 'false',
            'created_at' => '2026-12-11 10:00:00',
        ];
        $row['is_primary'] = \in_array($row['is_primary'], ['true', true], true) ? 'true' : 'false';

        $this->connection->executeStatement(
            'INSERT INTO listing_media (id, listing_id, file_key, mime_type, width, height, size_bytes, position, is_primary, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '.$row['is_primary'].', ?)',
            [$row['id'], $row['listing_id'], $row['file_key'], $row['mime_type'], $row['width'], $row['height'], $row['size_bytes'], $row['position'], $row['created_at']],
        );
    }
}
