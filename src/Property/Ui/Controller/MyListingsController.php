<?php

declare(strict_types=1);

namespace App\Property\Ui\Controller;

use App\Identity\Domain\Permission;
use App\Property\Application\ListingTransitionService;
use App\Property\Application\OwnerListingActions;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Ui\Support\DraftFactory;
use App\Property\Ui\Support\ListingAction;
use App\Property\Ui\Support\ListingRow;
use App\Property\Ui\Support\ManagedListings;
use App\Property\Ui\Support\SubmissionCheck;
use App\Property\Ui\Support\SubmissionReport;
use App\Property\Ui\Support\WizardStep;
use App\Property\Ui\Support\WorkspaceScopes;
use App\Shared\Domain\DomainError;
use App\Shared\Infrastructure\Http\WriteQuota;
use App\Shared\Infrastructure\Http\WriteThrottle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Mes annonces" (cahier §4.5) : toutes les annonces que l'utilisateur gere, seul (particulier) ou via ses agences,
 * filtrables par espace (selecteur proprietaire/agence) et par statut, avec le motif d'une decision defavorable et les
 * actions permises : corriger puis resoumettre, soumettre, archiver, restaurer, annuler un brouillon, dupliquer.
 *
 * Les listes viennent des lectures SCOPEES du depot (particulier : ses biens sans agence ; agence : par adhesion) ;
 * chaque action repasse par ManagedListings (Voter) puis par ListingTransitionService (etat + permission + audit).
 */
#[Route('/{_locale}/my-listings', requirements: ['_locale' => self::LOCALES])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class MyListingsController extends PropertyUiController
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly ListingRepository $listings,
        private readonly ListingMediaRepository $media,
        private readonly WorkspaceScopes $scopes,
        private readonly ManagedListings $managed,
        private readonly ListingTransitionService $transitions,
        private readonly SubmissionCheck $submission,
        private readonly DraftFactory $drafts,
        private readonly OwnerListingActions $ownerActions,
        private readonly WriteThrottle $throttle,
    ) {
    }

    #[Route('', name: 'app_my_listings', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $visible = $this->scopes->visible($user);
        $requested = $request->query->getString('scope', 'all');
        $selected = 'all' === $requested ? null : $this->scopes->findVisible($user, $requested);

        // Filtre, comptes et pagination se font en SQL : seules les annonces de la page sont chargees.
        $dbScope = match (true) {
            null === $selected => ListingRepository::SCOPE_ALL,
            null === $selected->organization => ListingRepository::SCOPE_PERSONAL,
            default => $selected->organization,
        };
        $counts = $this->listings->countMineByStatus($user, $dbScope);

        $status = ListingStatus::tryFrom($request->query->getString('status'));
        $matching = null === $status ? array_sum($counts) : ($counts[$status->value] ?? 0);

        $pages = max(1, (int) ceil($matching / self::PER_PAGE));
        $page = max(1, min($pages, $request->query->getInt('page', 1)));
        $listings = $this->listings->findMinePage($user, $dbScope, $status, $page, self::PER_PAGE);
        $photos = $this->listings->findPrimaryMediaOf($listings);
        // Memo des decisions du Voter LOCAL a la requete : le controleur est un service partage, une propriete garderait
        // la decision d'un utilisateur pour le suivant (noyau ou worker reutilise).
        $decisions = [];
        $rows = [];
        foreach ($listings as $listing) {
            $rows[] = $this->row($listing, $photos[$listing->getId()->toRfc4122()] ?? null, $decisions);
        }

        return $this->privatePage('property/my_listings/index.html.twig', [
            'rows' => $rows,
            'scopes' => $visible,
            'scope_key' => $selected->key ?? 'all',
            'status' => $status,
            'statuses' => array_values(array_filter(ListingStatus::cases(), static fn (ListingStatus $s): bool => ListingStatus::Deleted !== $s)),
            'counts' => $counts,
            'total' => \array_sum($counts),
            'page' => $page,
            'pages' => $pages,
            'locale' => $request->getLocale(),
        ]);
    }

    #[Route('/{id}/{action}', name: 'app_listing_action', requirements: ['id' => self::UUID, 'action' => ListingAction::URL_REQUIREMENT], methods: ['POST'])]
    public function action(Request $request, string $id, string $action): Response
    {
        $action = ListingAction::from($action);
        $this->assertCsrf($request, $action->csrfTokenId($id));
        $user = $this->currentUser();
        $listing = $this->managed->get($id, $action->permission());

        try {
            if (ListingAction::Duplicate === $action) {
                $this->throttle->consume(WriteQuota::Draft, $user->getId());
                $copy = $this->drafts->duplicate($user, $listing);
                $this->addFlash('success', 'property.my.duplicated');

                return $this->redirectToRoute('app_listing_step', ['id' => $copy->getId()->toRfc4122(), 'step' => WizardStep::Description->value]);
            }

            // Quota du cycle de vie (L3-n) : apres CSRF et droits, avant toute lecture/ecriture metier.
            $this->throttle->consume(WriteQuota::Lifecycle, $user->getId());

            $transition = $action->transition($listing->getStatus());
            \assert(null !== $transition);

            if (ListingAction::Submit === $action) {
                $report = $this->submission->inspect($listing);
                if (!$report->isReady()) {
                    return $this->privatePage('property/wizard/review.html.twig', $this->reviewContext($listing, $report), Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            if ($action->isOwnerLifecycle()) {
                $this->ownerActions->apply($listing, $transition, $user);
            } else {
                $this->transitions->apply($listing, $transition, $user);
            }
        } catch (DomainError $e) {
            if (ListingAction::Submit === $action) {
                return $this->privatePage('property/wizard/review.html.twig', $this->reviewContext($listing, $this->submission->inspect($listing)) + ['error' => $e->getErrorCode()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $e->getErrorCode());

            return $this->redirectToRoute('app_my_listings');
        }

        $this->addFlash('success', 'property.my.done.'.$action->value);

        return $this->redirectToRoute('app_my_listings');
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewContext(Listing $listing, SubmissionReport $report): array
    {
        return [
            'listing' => $listing,
            'property' => $listing->getProperty(),
            'report' => $report,
            'media_count' => $this->media->countFor($listing),
            'can_submit' => true,
            'current' => WizardStep::Review->value,
            'step' => WizardStep::Review,
        ];
    }

    /**
     * @param array<string, bool> $decisions memo des decisions du Voter de la requete, par "espace|permission"
     */
    private function row(Listing $listing, ?ListingMedia $primary, array &$decisions): ListingRow
    {
        $status = $listing->getStatus();
        $actions = [];
        foreach ([...ListingAction::ownerLifecycle(), ListingAction::Archive, ListingAction::Delete, ListingAction::Restore] as $action) {
            $transition = $action->transition($status);
            if (null !== $transition && $listing->canApply($transition) && $this->can($action->permission(), $listing, $decisions)) {
                $actions[] = $action->value;
            }
        }
        if (\in_array($status, [ListingStatus::Draft, ListingStatus::NeedsCorrection], true) && $this->can(ListingAction::Submit->permission(), $listing, $decisions)) {
            $actions[] = ListingAction::Submit->value;
        }
        if ($this->can(ListingAction::Duplicate->permission(), $listing, $decisions)) {
            $actions[] = ListingAction::Duplicate->value;
        }

        return new ListingRow(
            $listing,
            $primary,
            $actions,
            $status->isContentEditable() && $this->can(Permission::ListingUpdate, $listing, $decisions),
        );
    }

    /**
     * Decision du Voter, calculee une fois par (espace du bien, permission) : pour une annonce non supprimee, le droit de
     * gestion ne depend que du bien (proprietaire ou adhesion a l'agence), pas de l'annonce. Evite une requete d'adhesion
     * par annonce et par bouton.
     *
     * @param array<string, bool> $decisions
     */
    private function can(Permission $permission, Listing $listing, array &$decisions): bool
    {
        $key = ($listing->getProperty()->getOrganization()?->getId()->toRfc4122() ?? 'me').'|'.$permission->value;

        return $decisions[$key] ??= $this->managed->can($permission, $listing);
    }
}
