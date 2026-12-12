<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaVariant;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Media\Infrastructure\Image\GdImageProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Produit les miniatures d'une photo a partir de l'image stockee.
 *
 * IDEMPOTENT : cles de fichiers deterministes (ecrasement atomique), rien a faire si la photo a ete
 * supprimee entre-temps ou si ses miniatures sont deja la. Rejouable sans risque par Messenger (retry).
 */
final class ThumbnailGenerator
{
    public function __construct(
        private readonly ListingMediaRepository $media,
        private readonly MediaStorage $storage,
        private readonly GdImageProcessor $processor,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return bool true si des miniatures ont ete (re)generees, false si rien a faire
     *
     * @throws MediaStorageException fichier original illisible (transitoire : Messenger reessaie)
     * @throws MediaError            image stockee indecodable (definitif)
     */
    public function generate(string $mediaId): bool
    {
        $media = $this->media->findOneByIdString($mediaId);
        if (null === $media) {
            return false;
        }

        $complete = $media->areThumbnailsReady();
        foreach (MediaVariant::generated() as $variant) {
            $complete = $complete && $this->storage->exists($media->storageKey($variant));
        }
        if ($complete) {
            return false;
        }

        $original = $this->storage->read($media->storageKey(MediaVariant::Large));
        foreach (MediaVariant::generated() as $variant) {
            $maxSide = $variant->maxSide();
            \assert(null !== $maxSide);
            $this->storage->write($media->storageKey($variant), $this->processor->resize($original, $media->getMimeType(), $maxSide)->bytes);
        }

        $media->markThumbnailsReady($this->clock->now());
        $this->entityManager->flush();

        return true;
    }
}
