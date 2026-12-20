<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Identity\Application\OrganizationProfileReader;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\MediaStorageException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Logo d'une agence : servi SEULEMENT si le profil public est active (sinon 404, identique a "agence inconnue"). Le stockage est hors de
 * public/ ; le type vient de la base, jamais d'une saisie ; aucun script ni style possible meme si un navigateur "reniflait" le contenu.
 */
final class AgencyLogoController extends AbstractController
{
    /** Courte : l'agence peut desactiver son profil ou changer de logo. */
    private const MAX_AGE = 3600;

    public function __construct(
        private readonly OrganizationProfileReader $profiles,
        private readonly MediaStorage $storage,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/media/agency/{slug}/logo', name: 'public_agency_logo', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'])]
    public function show(Request $request, string $slug): Response
    {
        $logo = $this->profiles->findEnabledLogo($slug);
        if (null === $logo) {
            throw new NotFoundHttpException();
        }

        try {
            $contents = $this->storage->read($logo['key']);
        } catch (MediaStorageException $e) {
            $this->logger->error('Agency logo file is missing or unreadable.', ['slug' => $slug, 'exception' => $e]);

            throw new NotFoundHttpException(previous: $e);
        }

        $response = new Response($contents);
        $response->headers->set('Content-Type', $logo['mime']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'logo-'.$slug.'.'.pathinfo($logo['key'], \PATHINFO_EXTENSION)));
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->setEtag(hash('sha256', $logo['key']));
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->isNotModified($request);

        return $response;
    }
}
