<?php

declare(strict_types=1);

namespace App\Property\Ui\Controller;

use App\Identity\Domain\Permission;
use App\Property\Domain\Listing;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Ui\Support\ManagedListings;
use App\Property\Ui\Support\StepForms;
use App\Property\Ui\Support\SubmissionCheck;
use App\Property\Ui\Support\WizardStep;
use App\Shared\Domain\DomainError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Etapes de l'assistant sur un brouillon existant (type, localisation, caracteristiques, description et prix, photos,
 * contact, recapitulatif) et apercu du brouillon.
 *
 * - modifier exige listing.update ET un contenu modifiable (brouillon ou a corriger) ; sinon refus sans rien changer ;
 * - brouillon automatique : chaque etape s'enregistre a l'envoi, et le controleur Stimulus "autosave" renvoie le meme
 *   formulaire en arriere-plan (en-tete X-Autosave : reponse JSON, jamais de redirection) ;
 * - l'apercu est reserve a ceux qui GERENT le bien (proprietaire ou membres de l'agence), jamais aux moderateurs ni aux tiers.
 */
#[Route('/{_locale}/my-listings/{id}', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class ListingStepController extends PropertyUiController
{
    public function __construct(
        private readonly ManagedListings $managed,
        private readonly StepForms $steps,
        private readonly SubmissionCheck $submission,
        private readonly ListingMediaRepository $media,
    ) {
    }

    #[Route('/edit/{step}', name: 'app_listing_step', requirements: ['step' => WizardStep::URL_REQUIREMENT], methods: ['GET', 'POST'])]
    public function step(Request $request, string $id, string $step): Response
    {
        $wizardStep = WizardStep::from($step);
        $listing = $this->managed->get($id, Permission::ListingUpdate);
        if (!$listing->getStatus()->isContentEditable()) {
            $this->addFlash('error', 'property.listing.content_locked');

            return $this->redirectToRoute('app_my_listings');
        }

        if (!$wizardStep->isForm()) {
            if (!$request->isMethod('GET')) {
                throw new MethodNotAllowedHttpException(['GET']);
            }

            return WizardStep::Media === $wizardStep ? $this->mediaPage($listing) : $this->reviewPage($listing);
        }

        return $this->formStep($request, $listing, $wizardStep);
    }

    #[Route('/preview', name: 'app_listing_preview', methods: ['GET'])]
    public function preview(string $id): Response
    {
        $listing = $this->managed->get($id);

        return $this->privatePage('property/listing/preview.html.twig', [
            'listing' => $listing,
            'property' => $listing->getProperty(),
            'media' => $this->media->findOrdered($listing),
            'can_edit' => $listing->getStatus()->isContentEditable() && $this->managed->can(Permission::ListingUpdate, $listing),
        ]);
    }

    private function formStep(Request $request, Listing $listing, WizardStep $step): Response
    {
        $options = [
            'action' => $this->generateUrl('app_listing_step', ['id' => $listing->getId()->toRfc4122(), 'step' => $step->value]),
        ];
        if (WizardStep::Description === $step) {
            $options['operation'] = $listing->getOperation();
        }

        $form = $this->createForm($this->steps->formType($step), $this->steps->initialData($step, $listing), $options);
        $form->handleRequest($request);
        $autosave = '1' === $request->headers->get('X-Autosave');

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                /** @var array<string, mixed> $data */
                $data = $form->getData();
                $this->steps->save($step, $this->currentUser(), $listing, $data);

                if ($autosave) {
                    return new JsonResponse(['saved' => true]);
                }
                $this->addFlash('success', 'wizard.saved');

                return $this->redirectToRoute('app_listing_step', [
                    'id' => $listing->getId()->toRfc4122(),
                    'step' => ($step->next() ?? WizardStep::Review)->value,
                ]);
            } catch (DomainError $e) {
                $this->addDomainError($form, $e);
            }
        }

        if ($autosave && $form->isSubmitted()) {
            // Rien n'a ete enregistre : le navigateur affiche "non enregistre", la page garde ses erreurs au prochain envoi.
            return new JsonResponse(['saved' => false], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->privatePage('property/wizard/step.html.twig', [
            'listing' => $listing,
            'step' => $step,
            'form' => $form,
            'current' => $step->value,
            'autosave' => true,
        ], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    private function mediaPage(Listing $listing): Response
    {
        return $this->privatePage('property/wizard/media.html.twig', [
            'listing' => $listing,
            'media' => $this->media->findOrdered($listing),
            'current' => WizardStep::Media->value,
            'step' => WizardStep::Media,
        ]);
    }

    private function reviewPage(Listing $listing): Response
    {
        return $this->privatePage('property/wizard/review.html.twig', [
            'listing' => $listing,
            'property' => $listing->getProperty(),
            'report' => $this->submission->inspect($listing),
            'media_count' => $this->media->countFor($listing),
            'can_submit' => $this->managed->can(Permission::ListingPublish, $listing),
            'current' => WizardStep::Review->value,
            'step' => WizardStep::Review,
        ]);
    }
}
