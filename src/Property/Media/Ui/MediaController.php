<?php

declare(strict_types=1);

namespace App\Property\Media\Ui;

use App\Identity\Domain\Permission;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\MediaStorageException;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Domain\MediaVariant;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Service des photos : SEUL point d'acces aux fichiers (le stockage est hors de public/).
 *
 * - l'acces suit ListingVoter (listing.view) : annonce publiee/reservee ET non expiree = publique ; brouillon, expiree et autres etats =
 *   gestionnaires de l'annonce (et moderateur hors brouillon) ;
 * - un tiers recoit 404, identique a "photo inconnue" : on ne revele pas qu'une photo privee existe ;
 * - jamais de nom de fichier venu du client : le type vient de la base, le nom est fabrique ici.
 */
final class MediaController extends AbstractController
{
    /** Duree de cache d'une photo publique (secondes) : courte, car l'annonce peut etre retiree. */
    private const PUBLIC_MAX_AGE = 3600;

    public function __construct(
        private readonly ListingMediaRepository $media,
        private readonly MediaStorage $storage,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/media/{id}/{variant}', name: 'property_media', requirements: ['id' => Requirement::UUID, 'variant' => 'thumb|medium|large'], methods: ['GET'])]
    public function show(Request $request, string $id, string $variant): Response
    {
        $media = $this->media->findOneByIdString($id);
        if (null === $media || !$this->isGranted(Permission::ListingView->value, $media->getListing())) {
            throw new NotFoundHttpException();
        }

        $requested = MediaVariant::from($variant);
        // Miniatures pas encore produites (tache asynchrone) : on sert l'image stockee, sans la mettre en cache sous l'URL de la miniature.
        $ready = MediaVariant::Large === $requested || ($media->areThumbnailsReady() && $this->storage->exists($media->storageKey($requested)));
        $key = $media->storageKey($ready ? $requested : MediaVariant::Large);

        try {
            $size = $this->storage->size($key);
            $stream = $this->storage->stream($key);
        } catch (MediaStorageException $e) {
            $this->logger->error('Media file is missing or unreadable.', ['media' => $id, 'exception' => $e]);

            throw new NotFoundHttpException(previous: $e);
        }

        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        });
        $this->secure($response, $media, $key, $size);

        $publiclyVisible = $media->getListing()->isPubliclyVisibleAt($this->clock->now());
        if (!$ready) {
            // Repli sur l'image stockee : revalidee a chaque fois ; jamais conservee quand l'annonce n'est pas publique (brouillon, etc.).
            $response->headers->set('Cache-Control', $publiclyVisible ? 'private, no-cache' : 'private, no-store');
        } elseif ($publiclyVisible) {
            $response->setPublic();
            $response->setMaxAge(self::PUBLIC_MAX_AGE);
            $response->setEtag(hash('sha256', $key));
            // Symfony ajouterait "private, max-age=0" des qu'une session est lue (voter) : ce contenu est identique pour tous.
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
            if ($response->isNotModified($request)) {
                fclose($stream); // 304 : le corps n'est pas envoye
            }
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    private function secure(Response $response, ListingMedia $media, string $key, int $size): void
    {
        $extension = pathinfo($key, \PATHINFO_EXTENSION);
        $response->headers->set('Content-Type', $media->getMimeType());
        $response->headers->set('Content-Length', (string) $size);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'photo-'.$media->getId()->toRfc4122().'.'.$extension));
        // Meme si un navigateur "reniflait" le contenu : aucun script, aucun style, aucune ressource, sandbox.
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
    }
}
