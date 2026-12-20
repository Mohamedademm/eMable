<?php

declare(strict_types=1);

namespace App\Admin\Moderation\Ui;

use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use App\Property\Application\ListingModerationService;
use App\Property\Domain\City;
use App\Property\Domain\Listing;
use App\Property\Domain\PropertyType;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Shared\Domain\DomainError;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Ecrans de moderation (cahier §5.4, plan Lot 3 L3-a / L3-b) : file, recherche par reference, fiche de revue et
 * decisions. REGLES :
 *  - seule porte d'ecriture = ListingModerationService (jamais ListingTransitionService, jamais un depot) ;
 *  - aucune action GET ne modifie l'etat : les decisions sont des POST, jeton CSRF PROPRE a l'action et a l'annonce ;
 *  - le jeton de version affiche avec la fiche est renvoye et controle par le service (decision sur version perimee refusee) ;
 *  - un brouillon (ou une annonce supprimee) n'existe pas pour un moderateur : 404, comme une annonce inconnue ;
 *  - une annonce que le moderateur gere lui-meme : 403 (conflit d'interets) ;
 *  - tout texte affiche (titre, description, motif, noms) est echappe par Twig.
 */
#[Route('/{_locale}/admin/moderation', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminModerationView)]
final class ModerationController extends AdminController
{
    private const FILTER_MAX_LENGTH = 100;
    private const ACTION_SEGMENT = '[a-z_]+';
    private const PUBLISH_BLOCKED = 'property.listing.incomplete';

    /** Erreurs de saisie du motif : la fiche est reaffichee (422) avec le texte saisi, rien n'est ecrit. */
    private const REASON_ERRORS = ['property.listing.reason_required', 'property.moderation.reason_length', 'property.moderation.reason_links'];

    public function __construct(
        private readonly ListingModerationService $moderation,
        private readonly ListingRepository $listings,
        private readonly ReviewSheetFactory $sheets,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Convention du back-office (matrice d'acces du socle) : identifiant de jeton d'une ressource designee par sa cle.
     * Les decisions utilisent ModerationAction::csrfTokenId() (action ET annonce) ; ceci ne sert pas a les valider.
     */
    public static function csrfTokenId(string $key): string
    {
        return 'moderation_'.$key;
    }

    #[Route('', name: 'admin_moderation_queue', methods: ['GET'])]
    public function queue(Request $request): Response
    {
        $filters = [
            'status' => $this->text($request, 'status'),
            'type' => $this->text($request, 'type'),
            'city' => $this->text($request, 'city'),
            'older_than_days' => $this->text($request, 'older_than_days', 5),
            'sort' => $this->text($request, 'sort'),
        ];
        $page = $this->moderation->queuePage($this->currentUser(), array_filter($filters, static fn (string $v): bool => '' !== $v), max(1, $request->query->getInt('page', 1)));

        return $this->renderAdmin('admin/moderation/queue.html.twig', [
            'queue' => $page,
            'filters' => $filters,
            'statuses' => ListingModerationService::QUEUE_STATUSES,
            'types' => $this->entityManager->getRepository(PropertyType::class)->findBy([], ['sortOrder' => 'ASC']),
            // Filtre : seules les villes actives (d'un gouvernorat actif) sont proposees ; la file, elle, n'ecarte aucune annonce.
            'cities' => array_values(array_filter(
                $this->entityManager->getRepository(City::class)->findBy(['active' => true], ['code' => 'ASC']),
                static fn (City $city): bool => $city->getRegion()->isActive(),
            )),
            'now' => $this->clock->now(),
        ]);
    }

    /**
     * Recherche par reference (EM-AAAA-NNNNNN) : seul moyen d'atteindre une annonce publiee a suspendre ou suspendue a
     * reactiver (la file ne contient que les annonces a controler). GET sans effet de bord : redirection vers la fiche.
     */
    #[Route('/find', name: 'admin_moderation_find', methods: ['GET'])]
    public function find(Request $request): Response
    {
        $reference = strtoupper($this->text($request, 'reference', 20));
        $listing = 1 === preg_match('/^EM-\d{4}-\d{6}$/', $reference) ? $this->listings->findOneByReference($reference) : null;
        if (null === $listing || !$listing->getStatus()->isVisibleToModerators() || !$this->isGranted(Permission::ListingModerate->value, $listing)) {
            // Meme reponse pour "inconnue", "brouillon" et "geree par le moderateur" : on ne revele rien.
            $this->addFlash('error', 'admin.moderation.find.not_found');

            return $this->redirectToRoute('admin_moderation_queue');
        }

        return $this->redirectToRoute('admin_moderation_review', ['id' => $listing->getId()->toRfc4122()]);
    }

    #[Route('/{id}', name: 'admin_moderation_review', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function review(string $id): Response
    {
        return $this->reviewPage($this->reviewable($id));
    }

    #[Route('/{id}/{action}', name: 'admin_moderation_decide', requirements: ['id' => self::UUID, 'action' => self::ACTION_SEGMENT], methods: ['POST'])]
    #[RequiresPermission(Permission::AdminModerationDecide)]
    public function decide(Request $request, string $id, string $action): Response
    {
        // Segment inconnu = 404 (l'exigence de route reste generique : la liste des actions vit dans ModerationAction, une seule fois).
        $action = ModerationAction::tryFrom($action) ?? throw new NotFoundHttpException();
        // CSRF d'abord (jeton propre a l'action et a l'annonce), avant toute lecture de l'annonce.
        $this->assertCsrf($request, $action->csrfTokenId($id));

        $user = $this->currentUser();
        $listing = $this->reviewable($id);
        // Jeton de version OBLIGATOIRE : absent ou illisible = version impossible, le service refuse (conflit).
        $version = filter_var($request->request->getString('version'), \FILTER_VALIDATE_INT);
        $version = false === $version ? -1 : $version;
        $reason = $request->request->getString('reason');

        try {
            match ($action) {
                ModerationAction::TakeOver => $this->moderation->takeOver($listing, $user, $version),
                ModerationAction::Publish => $this->moderation->publish($listing, $user, $version),
                ModerationAction::RequestCorrection => $this->moderation->requestCorrection($listing, $user, $reason, $version),
                ModerationAction::Reject => $this->moderation->reject($listing, $user, $reason, $version),
                ModerationAction::Suspend => $this->moderation->suspend($listing, $user, $reason, $version),
                ModerationAction::Reactivate => $this->moderation->reactivate($listing, $user, $version),
            };
        } catch (DomainError $e) {
            if (\in_array($e->getErrorCode(), self::REASON_ERRORS, true)) {
                // Le motif est refuse AVANT toute ecriture : la fiche est reaffichee avec l'erreur au champ et le texte saisi.
                return $this->reviewPage($listing, ['action' => $action, 'error' => $e, 'reason' => $reason], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Version perimee, etat different, annonce prise par un autre moderateur... : rien n'a ete ecrit ; on recharge la fiche.
            // (Redirection plutot que re-affichage : apres une course perdue le gestionnaire d'entites peut etre ferme.)
            // Publication d'une annonce devenue incomplete (photo retiree...) : message propre au moderateur, pas celui du
            // proprietaire (« avant de la soumettre »). La fiche affiche deja les controles en echec.
            $this->addFlash('error', self::PUBLISH_BLOCKED === $e->getErrorCode() ? 'admin.moderation.review.publish_blocked' : $e->getErrorCode());

            return $this->redirectToRoute('admin_moderation_review', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'admin.moderation.flash.'.$action->value);

        return $action->isDecision()
            ? $this->redirectToRoute('admin_moderation_queue', [], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('admin_moderation_review', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array{action?: ModerationAction, error?: DomainError, reason?: string} $form
     */
    private function reviewPage(Listing $listing, array $form = [], int $status = Response::HTTP_OK): Response
    {
        return $this->renderAdmin('admin/moderation/review.html.twig', [
            'sheet' => $this->sheets->build($listing),
            'form_action' => $form['action'] ?? null,
            'form_error' => $form['error'] ?? null,
            'form_reason' => $form['reason'] ?? '',
        ], $status);
    }

    /**
     * Annonce visible d'un moderateur : inconnue, brouillon ou supprimee = 404 ; geree par lui-meme (conflit d'interets) = 403.
     */
    private function reviewable(string $id): Listing
    {
        $listing = $this->listings->find(Uuid::fromString($id));
        if (!$listing instanceof Listing || !$listing->getStatus()->isVisibleToModerators()) {
            throw new NotFoundHttpException();
        }
        if (!$this->isGranted(Permission::ListingModerate->value, $listing)) {
            throw $this->createAccessDeniedException('Moderation of this listing is not allowed.');
        }

        return $listing;
    }

    private function text(Request $request, string $name, int $max = self::FILTER_MAX_LENGTH): string
    {
        return mb_substr(trim($request->query->getString($name)), 0, $max);
    }
}
