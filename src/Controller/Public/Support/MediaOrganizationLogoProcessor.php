<?php

declare(strict_types=1);

namespace App\Controller\Public\Support;

use App\Identity\Application\OrganizationLogoProcessor;
use App\Identity\Application\StoredLogo;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\MediaStorageException;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Infrastructure\Image\GdImageProcessor;
use App\Property\Media\Infrastructure\Image\ImageInspector;
use Psr\Log\LoggerInterface;

/**
 * Adaptateur du logo d'agence (L4-j) : REUTILISE les controles et le stockage des photos d'annonce (Lot 2.B), sans les dupliquer.
 *  1. ImageInspector : taille, type REEL (jamais le nom ni le Content-Type client), coherence en-tete, dimensions avant tout decodage ;
 *  2. GdImageProcessor : re-encodage (metadonnees, EXIF/GPS et octets ajoutes disparaissent) puis reduction a LOGO_MAX_SIDE ;
 *  3. MediaStorage : cle fabriquee ICI (2 hexa / 32 hexa . extension fixe), fichier hors de public/.
 */
final class MediaOrganizationLogoProcessor implements OrganizationLogoProcessor
{
    /** Cote maximal du logo stocke (pixels). */
    public const LOGO_MAX_SIDE = 320;

    public function __construct(
        private readonly ImageInspector $inspector,
        private readonly GdImageProcessor $processor,
        private readonly MediaStorage $storage,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return positive-int */
    public function maxBytes(): int
    {
        return MediaPolicy::MAX_BYTES;
    }

    public function store(string $bytes): StoredLogo
    {
        $inspected = $this->inspector->inspect($bytes);
        $normalized = $this->processor->normalize($bytes, $inspected);
        $logo = $this->processor->resize($normalized->bytes, $normalized->mimeType, self::LOGO_MAX_SIDE);

        $key = bin2hex(random_bytes(1)).'/'.bin2hex(random_bytes(16)).'.'.MediaPolicy::ALLOWED_TYPES[$logo->mimeType];
        try {
            $this->storage->write($key, $logo->bytes);
        } catch (MediaStorageException $e) {
            $this->logger->error('Agency logo write failed.', ['exception' => $e]);

            throw MediaError::storageFailed();
        }

        return new StoredLogo($key, $logo->mimeType);
    }

    public function discard(string $key): void
    {
        try {
            $this->storage->delete($key);
        } catch (MediaStorageException $e) {
            $this->logger->error('Agency logo file could not be deleted.', ['exception' => $e]);
        }
    }
}
