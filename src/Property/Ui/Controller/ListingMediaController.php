<?php

declare(strict_types=1);

namespace App\Property\Ui\Controller;

use App\Identity\Domain\Permission;
use App\Property\Media\Application\MediaService;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Ui\Support\ManagedListings;
use App\Property\Ui\Support\WizardStep;
use App\Shared\Infrastructure\Http\WriteQuota;
use App\Shared\Infrastructure\Http\WriteThrottle;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Etape "Photos" : envoi (plusieurs fichiers), suppression, photo principale, legende, ordre (monter/descendre,
 * utilisable au clavier). Toute la securite des fichiers est dans MediaService (type reel, taille, dimensions,
 * re-encodage, cle aleatoire) ; ici : CSRF, acces (listing.update via ManagedListings : 404 pour un tiers, 403 sans
 * droit) et traduction des erreurs. Le nom du fichier envoye n'est jamais lu.
 */
#[Route('/{_locale}/my-listings/{id}/media', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class ListingMediaController extends PropertyUiController
{
    private const ACTIONS = 'delete|primary|caption|up|down';

    public function __construct(
        private readonly ManagedListings $managed,
        private readonly MediaService $service,
        private readonly ListingMediaRepository $media,
        private readonly WriteThrottle $throttle,
    ) {
    }

    public static function csrfTokenId(string $listingId): string
    {
        return 'listing_media_'.$listingId;
    }

    #[Route('', name: 'app_listing_media_upload', methods: ['POST'])]
    public function upload(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $listing = $this->managed->get($id, Permission::ListingUpdate);
        $user = $this->currentUser();

        $sent = $request->files->get('photos');
        $files = array_values(array_filter(\is_array($sent) ? $sent : [$sent], static fn (mixed $file): bool => $file instanceof UploadedFile));
        if ([] === $files) {
            $this->addFlash('error', 'property.media.empty');

            return $this->back($id);
        }

        // Quota d'ecriture (L3-n) : un jeton par photo traitee, avant tout traitement d'image.
        $this->throttle->consume(WriteQuota::PhotoUpload, $user->getId(), min(\count($files), MediaPolicy::MAX_PER_LISTING));

        $added = 0;
        $errors = [];
        foreach (\array_slice($files, 0, MediaPolicy::MAX_PER_LISTING) as $file) {
            if (!$file->isValid()) {
                $errors[] = \in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) ? 'property.media.too_large' : 'property.media.unreadable';
                continue;
            }
            try {
                $this->service->upload($user, $listing, $file->getPathname());
                ++$added;
            } catch (MediaError $e) {
                $errors[] = $e->getErrorCode();
            }
        }
        if (\count($files) > MediaPolicy::MAX_PER_LISTING) {
            $errors[] = 'property.media.limit_reached';
        }

        if ($added > 0) {
            $this->addFlash('success', 'wizard.media.uploaded');
        }
        foreach (array_unique($errors) as $code) {
            $this->addFlash('error', $code);
        }

        return $this->back($id);
    }

    #[Route('/{mediaId}/{action}', name: 'app_listing_media_action', requirements: ['mediaId' => self::UUID, 'action' => self::ACTIONS], methods: ['POST'])]
    public function manage(Request $request, string $id, string $mediaId, string $action): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $listing = $this->managed->get($id, Permission::ListingUpdate);
        $user = $this->currentUser();
        if ('delete' === $action) {
            $this->throttle->consume(WriteQuota::PhotoDelete, $user->getId());
        }

        try {
            match ($action) {
                'delete' => $this->service->delete($user, $listing, $mediaId),
                'primary' => $this->service->setPrimary($user, $listing, $mediaId),
                'caption' => $this->service->changeCaption($user, $listing, $mediaId, $request->request->getString('caption')),
                default => $this->service->reorder($user, $listing, $this->moved($this->media->findOrdered($listing), $mediaId, 'up' === $action ? -1 : 1)),
            };
            $this->addFlash('success', 'wizard.media.done.'.$action);
        } catch (MediaError $e) {
            $this->addFlash('error', $e->getErrorCode());
        }

        return $this->back($id);
    }

    /**
     * Nouvel ordre complet apres avoir deplace la photo d'un cran (sans effet en bout de liste).
     *
     * @param list<ListingMedia> $photos
     *
     * @return list<string>
     */
    private function moved(array $photos, string $mediaId, int $offset): array
    {
        $ids = array_map(static fn (ListingMedia $m): string => $m->getId()->toRfc4122(), $photos);
        $from = array_search($mediaId, $ids, true);
        if (false === $from) {
            throw MediaError::notFound();
        }
        $to = $from + $offset;
        if ($to >= 0 && $to < \count($ids)) {
            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        }

        return array_values($ids);
    }

    private function back(string $id): Response
    {
        return $this->redirectToRoute('app_listing_step', ['id' => $id, 'step' => WizardStep::Media->value]);
    }
}
