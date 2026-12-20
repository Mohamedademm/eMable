<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Application\OrganizationLogoProcessor;
use App\Identity\Application\OrganizationProfileError;
use App\Identity\Application\OrganizationProfileService;
use App\Identity\Domain\Organization;
use App\Identity\Domain\Permission;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Identity\Ui\Form\OrganizationProfileFormType;
use App\Shared\Domain\DomainError;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Profil public d'une agence : edition par l'administrateur (proprietaire) de CETTE agence (L4-j, permission org.update).
 *
 * Double barriere comme OrganizationController : l'agence est resolue a travers l'ADHESION de l'utilisateur (aucune adhesion = 404, on ne revele
 * pas l'existence d'une autre agence ; une adhesion sans droit = 403 par le Voter). L'identifiant de l'URL n'est donc JAMAIS une autorisation.
 */
#[Route('/{_locale}', requirements: ['_locale' => self::LOCALES])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class OrganizationProfileController extends IdentityController
{
    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly OrganizationProfileService $profiles,
        private readonly OrganizationLogoProcessor $logos,
    ) {
    }

    #[Route('/organizations/{id}/profile', name: 'app_organization_profile', requirements: ['id' => self::UUID], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $id): Response
    {
        $membership = $this->memberships->findOneForUserAndOrganization($this->currentUser()->getId(), Uuid::fromString($id));
        if (null === $membership) {
            throw $this->createNotFoundException();
        }
        $organization = $membership->getOrganization();
        $this->denyAccessUnlessGranted(Permission::OrgUpdate->value, $organization);

        $form = $this->createForm(OrganizationProfileFormType::class, [
            'enabled' => $organization->isPublicProfileEnabled(),
            'description' => $organization->getPublicDescription(),
            'areas' => $organization->getPublicAreas(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->save($form, $organization)) {
            $this->addFlash('success', 'org.profile.saved');

            return $this->redirectToRoute('app_organization_profile', ['id' => $organization->getId()->toRfc4122()]);
        }

        return $this->noStore($this->render('identity/organization_profile/edit.html.twig', [
            'organization' => $organization,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function save(FormInterface $form, Organization $organization): bool
    {
        $logo = $form->get('logo')->getData();
        $bytes = null;
        if ($logo instanceof UploadedFile) {
            if (!$logo->isValid()) {
                $form->get('logo')->addError(new FormError('property.media.unreadable'));

                return false;
            }
            // Le chemin vient de PHP (fichier temporaire de l'envoi) ; le NOM d'origine n'est jamais lu. Lecture bornee a la taille maximale + 1.
            $bytes = @file_get_contents($logo->getPathname(), false, null, 0, $this->logos->maxBytes() + 1);
            if (false === $bytes) {
                $form->get('logo')->addError(new FormError('property.media.unreadable'));

                return false;
            }
        }

        try {
            $this->profiles->update(
                $this->currentUser(),
                $organization,
                (bool) $form->get('enabled')->getData(),
                $form->get('description')->getData(),
                $form->get('areas')->getData(),
                $bytes,
                (bool) $form->get('removeLogo')->getData(),
            );
        } catch (OrganizationProfileError $e) {
            $field = 'identity.profile.areas_too_long' === $e->getErrorCode() ? 'areas' : 'description';
            $form->get($field)->addError(new FormError('identity.validation.too_long'));

            return false;
        } catch (DomainError $e) {
            // Logo refuse : le motif est une cle de traduction (type, taille, dimensions, image abimee...).
            $form->get('logo')->addError(new FormError($e->getErrorCode()));

            return false;
        }

        return true;
    }
}
