<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Application\ActorAccess;
use App\Property\Domain\Listing;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Media\Infrastructure\Image\GdImageProcessor;
use App\Property\Media\Infrastructure\Image\ImageInspector;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Photos d'une annonce : envoi, suppression, ordre, photo principale, legendes (L2-g).
 *
 * Chaque action : autorisation (ListingVoter, permission listing.update) -> etat de l'annonce (photos modifiables
 * seulement en brouillon ou a corriger, comme le reste du contenu) -> controles du fichier -> transaction avec
 * VERROU de la ligne d'annonce (deux envois simultanes ne depassent jamais 20 photos, deux reordonnancements
 * ne se melangent pas) -> audit dans la meme transaction.
 *
 * Le nom du fichier envoye n'est JAMAIS lu : seul le contenu compte, le stockage utilise une cle aleatoire.
 */
final class MediaService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ListingMediaRepository $media,
        private readonly MediaStorage $storage,
        private readonly ImageInspector $inspector,
        private readonly GdImageProcessor $processor,
        private readonly ActorAccess $access,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Envoi depuis un fichier temporaire (ex. UploadedFile::getPathname()). Le chemin n'est utilise que pour LIRE et doit venir de PHP
     * (fichier temporaire d'un envoi), JAMAIS d'une saisie utilisateur ; le nom d'origine du fichier n'est pas un parametre.
     *
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function upload(User $actor, Listing $listing, string $path, ?string $caption = null): ListingMedia
    {
        $this->assertCanEdit($actor, $listing);
        $caption = ListingMedia::cleanCaption($caption);

        // Taille lue sur le fichier AVANT de le charger, puis recontrolee sur ce qui a ete lu (le fichier peut grossir entre-temps).
        $size = is_file($path) ? @filesize($path) : false;
        if (false === $size) {
            throw MediaError::unreadable();
        }
        if ($size > MediaPolicy::MAX_BYTES) {
            throw MediaError::tooLarge();
        }
        $bytes = @file_get_contents($path, false, null, 0, MediaPolicy::MAX_BYTES + 1);
        if (false === $bytes) {
            throw MediaError::unreadable();
        }

        return $this->uploadBytes($actor, $listing, $bytes, $caption);
    }

    /**
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function uploadBytes(User $actor, Listing $listing, string $bytes, ?string $caption = null): ListingMedia
    {
        $this->assertCanEdit($actor, $listing);
        $caption = ListingMedia::cleanCaption($caption);
        // Pre-controle bon marche avant de decoder une image ; le vrai controle est sous verrou (et en base par trigger).
        if ($this->media->countFor($listing) >= MediaPolicy::MAX_PER_LISTING) {
            throw MediaError::limitReached();
        }

        $inspected = $this->inspector->inspect($bytes);
        $processed = $this->processor->normalize($bytes, $inspected);

        $fileKey = bin2hex(random_bytes(1)).'/'.bin2hex(random_bytes(16));
        $now = $this->clock->now();
        $storageKey = $fileKey.'.'.MediaPolicy::ALLOWED_TYPES[$processed->mimeType];

        try {
            $this->storage->write($storageKey, $processed->bytes);
        } catch (MediaStorageException $e) {
            $this->logger->error('Media write failed.', ['exception' => $e]);

            throw MediaError::storageFailed();
        }

        try {
            $media = $this->locked($listing, function () use ($actor, $listing, $fileKey, $processed, $caption, $now): ListingMedia {
                $existing = $this->media->findOrdered($listing, true);
                if (\count($existing) >= MediaPolicy::MAX_PER_LISTING) {
                    throw MediaError::limitReached();
                }

                $media = ListingMedia::create(
                    $listing,
                    $fileKey,
                    $processed->mimeType,
                    $processed->width,
                    $processed->height,
                    \strlen($processed->bytes),
                    \count($existing),
                    null === $this->primaryOf($existing),
                    $caption,
                    $now,
                );
                $this->entityManager->persist($media);
                $this->record('property.media.added', $actor, $listing, $media, ['mime' => $processed->mimeType, 'bytes' => \strlen($processed->bytes), 'position' => $media->getPosition()]);
                $this->entityManager->flush();

                return $media;
            });
        } catch (\Throwable $e) {
            // Le fichier n'a plus de ligne : on ne laisse pas d'orphelin.
            $this->discard($storageKey);

            throw $e;
        }

        try {
            $this->bus->dispatch(new GenerateThumbnails($media->getId()->toRfc4122()));
        } catch (\Throwable $e) {
            // Sans miniature la photo reste servie (variante "large") ; la tache pourra etre relancee.
            $this->logger->warning('Thumbnail message could not be dispatched.', ['exception' => $e]);
        }

        return $media;
    }

    /**
     * Supprime la ligne ET les fichiers : la ligne dans une transaction (avec renumerotation et nouvelle photo
     * principale), les fichiers une fois la transaction validee (un echec de suppression de fichier ne ressuscite pas la ligne).
     *
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function delete(User $actor, Listing $listing, string $mediaId): void
    {
        $this->assertCanEdit($actor, $listing);

        $keys = $this->locked($listing, function () use ($actor, $listing, $mediaId): array {
            $all = $this->media->findOrdered($listing, true);
            $target = $this->find($all, $mediaId);

            $keys = $target->allStorageKeys();
            $wasPrimary = $target->isPrimary();
            $this->record('property.media.deleted', $actor, $listing, $target, ['position' => $target->getPosition()]);
            $this->entityManager->remove($target);
            $this->entityManager->flush();

            $remaining = array_values(array_filter($all, static fn (ListingMedia $m): bool => $m !== $target));
            foreach ($remaining as $position => $media) {
                $media->moveTo($position);
            }
            if ($wasPrimary && [] !== $remaining) {
                $remaining[0]->markPrimary();
            }
            $this->entityManager->flush();

            return $keys;
        });

        foreach ($keys as $key) {
            $this->discard($key);
        }
    }

    /**
     * @param list<string> $orderedIds identifiants de TOUTES les photos de l'annonce, dans le nouvel ordre
     *
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function reorder(User $actor, Listing $listing, array $orderedIds): void
    {
        $this->assertCanEdit($actor, $listing);

        $this->locked($listing, function () use ($actor, $listing, $orderedIds): void {
            $all = $this->media->findOrdered($listing, true);
            $byId = [];
            foreach ($all as $media) {
                $byId[$media->getId()->toRfc4122()] = $media;
            }

            $wanted = $orderedIds;
            if (\count($wanted) !== \count($byId) || \count(array_unique($wanted)) !== \count($wanted)) {
                throw MediaError::orderInvalid();
            }
            foreach ($wanted as $id) {
                if (!isset($byId[$id])) {
                    throw MediaError::orderInvalid();
                }
            }

            foreach ($wanted as $position => $id) {
                $byId[$id]->moveTo($position);
            }
            $this->audit->record('property.media.reordered', $actor->getId(), $listing->getProperty()->getOrganization()?->getId(), 'listing', $listing->getId()->toRfc4122(), ['count' => \count($wanted)]);
            $this->entityManager->flush();
        });
    }

    /**
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function setPrimary(User $actor, Listing $listing, string $mediaId): void
    {
        $this->assertCanEdit($actor, $listing);

        $this->locked($listing, function () use ($actor, $listing, $mediaId): void {
            $all = $this->media->findOrdered($listing, true);
            $target = $this->find($all, $mediaId);
            if ($target->isPrimary()) {
                return;
            }

            // Deux flush : l'index unique partiel (une seule principale) refuse un instant ou deux lignes l'ont.
            $previous = $this->primaryOf($all);
            if (null !== $previous) {
                $previous->unmarkPrimary();
                $this->entityManager->flush();
            }
            $target->markPrimary();
            $this->record('property.media.primary_changed', $actor, $listing, $target, []);
            $this->entityManager->flush();
        });
    }

    /**
     * @throws MediaError
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    public function changeCaption(User $actor, Listing $listing, string $mediaId, ?string $caption): void
    {
        $this->assertCanEdit($actor, $listing);
        $caption = ListingMedia::cleanCaption($caption);

        $this->locked($listing, function () use ($actor, $listing, $mediaId, $caption): void {
            $target = $this->find($this->media->findOrdered($listing, true), $mediaId);
            $target->changeCaption($caption);
            $this->record('property.media.caption_changed', $actor, $listing, $target, []);
            $this->entityManager->flush();
        });
    }

    /**
     * Voter, puis etat : jamais de photo modifiee dans une annonce soumise, publiee, rejetee... (comme le contenu).
     */
    private function assertCanEdit(User $actor, Listing $listing): void
    {
        $this->access->assertGranted($actor, Permission::ListingUpdate->value, $listing);
        if (!$listing->getStatus()->isContentEditable()) {
            throw MediaError::locked($listing->getStatus()->value);
        }
    }

    /**
     * Transaction avec verrou de la ligne d'annonce : les operations sur les photos d'UNE annonce sont serialisees.
     * Les regles metier refusees levent AVANT tout flush (l'EntityManager reste utilisable).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(Listing $listing, callable $work): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $connection->executeQuery('SELECT id FROM listing WHERE id = ? FOR UPDATE', [$listing->getId()->toRfc4122()])->fetchOne();
            $this->entityManager->refresh($listing);
            if (!$listing->getStatus()->isContentEditable()) {
                throw MediaError::locked($listing->getStatus()->value);
            }
            $result = $work();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /**
     * @param list<ListingMedia> $media
     */
    private function find(array $media, string $id): ListingMedia
    {
        foreach ($media as $candidate) {
            if ($candidate->getId()->toRfc4122() === $id) {
                return $candidate;
            }
        }

        throw MediaError::notFound();
    }

    /**
     * @param list<ListingMedia> $media
     */
    private function primaryOf(array $media): ?ListingMedia
    {
        foreach ($media as $candidate) {
            if ($candidate->isPrimary()) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, scalar> $context
     */
    private function record(string $action, User $actor, Listing $listing, ListingMedia $media, array $context): void
    {
        $this->audit->record($action, $actor->getId(), $listing->getProperty()->getOrganization()?->getId(), 'listing', $listing->getId()->toRfc4122(), ['reference' => $listing->getReference(), 'media_id' => $media->getId()->toRfc4122()] + $context);
    }

    private function discard(string $storageKey): void
    {
        try {
            $this->storage->delete($storageKey);
        } catch (MediaStorageException $e) {
            // Fichier orphelin : a nettoyer par maintenance ; ne bloque jamais l'utilisateur.
            $this->logger->error('Media file could not be deleted.', ['exception' => $e]);
        }
    }
}
