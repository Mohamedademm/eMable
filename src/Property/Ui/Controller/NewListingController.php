<?php

declare(strict_types=1);

namespace App\Property\Ui\Controller;

use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Operation;
use App\Property\Domain\PropertyType;
use App\Property\Ui\Form\LocationFormType;
use App\Property\Ui\Support\DraftFactory;
use App\Property\Ui\Support\ReferenceChoices;
use App\Property\Ui\Support\WorkspaceScope;
use App\Property\Ui\Support\WorkspaceScopes;
use App\Shared\Domain\DomainError;
use App\Shared\Infrastructure\Http\WriteQuota;
use App\Shared\Infrastructure\Http\WriteThrottle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Creation d'une annonce : etapes 1 (transaction + espace proprietaire/agence), 2 (type) et 3 (localisation).
 *
 * Les etapes 1 et 2 ne modifient rien : leurs choix voyagent dans l'URL (GET) et sont REVALIDES a chaque etape
 * (operation connue, espace autorise pour l'utilisateur, type actif). Le brouillon (bien + annonce) est cree a
 * l'envoi de l'etape 3 ; ensuite chaque etape est enregistree sur le brouillon (ListingStepController).
 * Le statut, le proprietaire et l'organisation ne viennent JAMAIS du navigateur : proprietaire = utilisateur connecte,
 * agence = une de SES adhesions avec le droit de creer.
 */
#[Route('/{_locale}/my-listings/new', requirements: ['_locale' => self::LOCALES])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class NewListingController extends PropertyUiController
{
    public function __construct(
        private readonly WorkspaceScopes $scopes,
        private readonly ReferenceChoices $choices,
        private readonly DraftFactory $drafts,
        private readonly WriteThrottle $throttle,
    ) {
    }

    #[Route('', name: 'app_listing_new', methods: ['GET'])]
    public function transaction(Request $request): Response
    {
        $user = $this->currentUser();
        $selected = $this->scopes->findCreatable($user, $request->query->getString('scope', WorkspaceScope::ME));

        return $this->privatePage('property/wizard/new_transaction.html.twig', [
            'scopes' => $this->scopes->creatable($user),
            'operations' => Operation::cases(),
            'operation' => Operation::tryFrom($request->query->getString('operation')) ?? Operation::Sale,
            'scope_key' => $selected->key ?? WorkspaceScope::ME,
            'current' => 'transaction',
        ]);
    }

    #[Route('/type', name: 'app_listing_new_type', methods: ['GET'])]
    public function type(Request $request): Response
    {
        $operation = Operation::tryFrom($request->query->getString('operation'));
        if (null === $operation) {
            return $this->redirectToRoute('app_listing_new');
        }
        $scope = $this->creationScope($request);

        return $this->privatePage('property/wizard/new_type.html.twig', [
            'operation' => $operation,
            'scope_key' => $scope->key,
            'types' => $this->choices->types(),
            'locale' => $this->choices->locale(),
            'selected' => $request->query->getString('type'),
            'current' => 'type',
        ]);
    }

    #[Route('/location', name: 'app_listing_new_location', methods: ['GET', 'POST'])]
    public function location(Request $request): Response
    {
        $operation = Operation::tryFrom($request->query->getString('operation'));
        if (null === $operation) {
            return $this->redirectToRoute('app_listing_new');
        }
        $scope = $this->creationScope($request);
        $type = $this->choices->typeByCode($request->query->getString('type'));
        if (!$type instanceof PropertyType) {
            return $this->redirectToRoute('app_listing_new_type', ['operation' => $operation->value, 'scope' => $scope->key]);
        }

        $query = ['operation' => $operation->value, 'scope' => $scope->key, 'type' => $type->getCode()];
        $form = $this->createForm(LocationFormType::class, ['hideExactAddress' => true], [
            'action' => $this->generateUrl('app_listing_new_location', $query),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array<string, mixed> $data */
            $data = $form->getData();
            $city = $data['city'] ?? null;
            if ($city instanceof City) {
                // Quota d'ecriture (L3-n) : apres le formulaire valide, avant toute ecriture.
                $this->throttle->consume(WriteQuota::Draft, $this->currentUser()->getId());
                try {
                    $district = $data['district'] ?? null;
                    $listing = $this->drafts->create($this->currentUser(), $scope->organization, $operation, $type, $city, [
                        'district' => $district instanceof District ? $district : null,
                        'addressLine' => $this->text($data['addressLine'] ?? null),
                        'latitude' => $this->text($data['latitude'] ?? null),
                        'longitude' => $this->text($data['longitude'] ?? null),
                        'hideExactAddress' => true === ($data['hideExactAddress'] ?? false),
                    ]);
                    $this->addFlash('success', 'wizard.draft_created');

                    return $this->redirectToRoute('app_listing_step', ['id' => $listing->getId()->toRfc4122(), 'step' => 'details']);
                } catch (DomainError $e) {
                    $this->addDomainError($form, $e);
                }
            }
        }

        return $this->privatePage('property/wizard/new_location.html.twig', [
            'form' => $form,
            'operation' => $operation,
            'scope_key' => $scope->key,
            'type' => $type,
            'locale' => $this->choices->locale(),
            'current' => 'location',
        ]);
    }

    /**
     * Espace demande, revalide : "moi" par defaut ; une agence seulement si l'utilisateur y a le droit de creer
     * (sinon 403 : on ne cree jamais dans l'espace d'un autre).
     */
    private function creationScope(Request $request): WorkspaceScope
    {
        $scope = $this->scopes->findCreatable($this->currentUser(), $request->query->getString('scope', WorkspaceScope::ME));
        if (null === $scope) {
            throw $this->createAccessDeniedException();
        }

        return $scope;
    }

    private function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
