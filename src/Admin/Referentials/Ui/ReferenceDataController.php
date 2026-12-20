<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ReferenceDataAdmin;
use App\Admin\Referentials\Application\ReferenceDataAdminError;
use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Admin\Referentials\Application\ReferenceDataAdminQuery;
use App\Admin\Shell\Ui\AdminController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Ecrans d'un referentiel (L4, tache 4.0) : liste (recherche, filtres, tri, pagination), creation, modification, activation.
 * Une sous-classe PAR referentiel porte son prefixe de route, son nom de route et sa permission
 * (#[RequiresPermission] : un attribut de classe n'est pas herite) ; toutes les actions sont ici.
 *
 * Regles : aucune action GET n'ecrit ; chaque ecriture est un POST avec un jeton CSRF propre a l'action (creation,
 * modification d'UNE ligne, activation, desactivation) ; aucune suppression n'existe ; un refus metier reaffiche le
 * formulaire (422) avec l'erreur AU CHAMP fautif et la saisie conservee.
 */
abstract class ReferenceDataController extends AdminController
{
    public function __construct(protected readonly ReferenceDataAdmin $admin)
    {
    }

    abstract protected static function kind(): ReferenceDataAdminKind;

    /**
     * Jeton CSRF d'une action : `new` (creation), `activate`, `deactivate`, ou l'identifiant de la ligne (modification).
     * Le dernier segment de l'URL de chaque route d'ecriture est cette cle.
     */
    public static function csrfTokenId(string $key): string
    {
        return 'admin_ref_'.static::kind()->singular().'_'.$key;
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $kind = static::kind();
        $query = ReferenceDataAdminQuery::fromArray($request->query->all(), $request->getLocale());
        $page = $this->admin->list($kind, $query);

        return $this->renderAdmin($this->template('index'), [
            'kind' => $kind,
            'query' => $query,
            'page' => $page,
            'parents' => $this->admin->parentChoices($kind, false),
            'categories' => ReferenceDataAdminKind::categories(),
            'activateTokenId' => self::csrfTokenId('activate'),
            'deactivateTokenId' => self::csrfTokenId('deactivate'),
            'sortDirections' => ['code' => $this->nextDirection($query, 'code'), 'name' => $this->nextDirection($query, 'name'), 'active' => $this->nextDirection($query, 'active'), 'sort_order' => $this->nextDirection($query, 'sort_order')],
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET'])]
    public function new(): Response
    {
        return $this->form(null, ['code' => '', 'parent' => '', 'name_fr' => '', 'name_ar' => '', 'name_en' => '', 'category' => '', 'sort_order' => '0']);
    }

    #[Route('/new', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->assertCsrf($request, self::csrfTokenId('new'));
        $input = $this->input($request);

        try {
            $this->admin->create(static::kind(), $this->currentUser()->getId(), $input);
        } catch (ReferenceDataAdminError $error) {
            return $this->form(null, $input, $error);
        }
        $this->addFlash('success', 'admin.refdata.flash.created');

        return $this->redirectToRoute($this->route('index'));
    }

    #[Route('/{id}', name: 'edit', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function edit(string $id): Response
    {
        $row = $this->admin->find(static::kind(), $id) ?? throw $this->createNotFoundException();

        return $this->form($row, [
            'code' => $row['code'],
            'parent' => (string) $row['parentCode'],
            'name_fr' => $row['name']['fr'],
            'name_ar' => $row['name']['ar'],
            'name_en' => $row['name']['en'],
            'category' => (string) $row['category'],
            'sort_order' => (string) $row['sortOrder'],
        ]);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function update(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $input = $this->input($request);

        try {
            $changed = $this->admin->update(static::kind(), $id, $this->currentUser()->getId(), $input);
        } catch (ReferenceDataAdminError $error) {
            if (null === $error->getField()) {
                throw $this->createNotFoundException();
            }

            return $this->form($this->admin->find(static::kind(), $id) ?? throw $this->createNotFoundException(), $input, $error);
        }
        $this->addFlash('success', $changed ? 'admin.refdata.flash.updated' : 'admin.refdata.flash.unchanged');

        return $this->redirectToRoute($this->route('index'));
    }

    #[Route('/{id}/activate', name: 'activate', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function activate(Request $request, string $id): Response
    {
        return $this->changeState($request, $id, true);
    }

    #[Route('/{id}/deactivate', name: 'deactivate', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function deactivate(Request $request, string $id): Response
    {
        return $this->changeState($request, $id, false);
    }

    private function changeState(Request $request, string $id, bool $active): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($active ? 'activate' : 'deactivate'));

        try {
            $changed = $this->admin->setActive(static::kind(), $id, $active, $this->currentUser()->getId());
        } catch (ReferenceDataAdminError) {
            throw $this->createNotFoundException();
        }
        $this->addFlash('success', $changed ? ($active ? 'admin.refdata.flash.activated' : 'admin.refdata.flash.deactivated') : 'admin.refdata.flash.unchanged');

        return $this->redirectToRoute($this->route('index'));
    }

    /**
     * @param array<string, mixed>|null $row   ligne en cours de modification (null = creation)
     * @param array<string, string>     $input saisie a afficher
     */
    private function form(?array $row, array $input, ?ReferenceDataAdminError $error = null): Response
    {
        $kind = static::kind();

        return $this->renderAdmin($this->template('form'), [
            'kind' => $kind,
            'row' => $row,
            'input' => $input,
            'error' => $error,
            'parents' => null === $row ? $this->admin->parentChoices($kind) : [],
            'categories' => ReferenceDataAdminKind::categories(),
            'tokenId' => self::csrfTokenId(null === $row ? 'new' : (string) $row['id']),
            'activateTokenId' => self::csrfTokenId('activate'),
            'deactivateTokenId' => self::csrfTokenId('deactivate'),
        ], null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Saisie de formulaire : textes seulement (toute autre forme est ignoree). `code` et `parent` ne sont transmis que
     * s'ils sont presents : en modification ils sont immuables et une valeur differente est refusee.
     *
     * @return array<string, string>
     */
    private function input(Request $request): array
    {
        $input = [];
        foreach (['code', 'parent', 'name_fr', 'name_ar', 'name_en', 'category', 'sort_order'] as $field) {
            if ($request->request->has($field)) {
                $value = $request->request->all()[$field] ?? '';
                $input[$field] = \is_string($value) ? $value : '';
            }
        }

        return $input;
    }

    private function nextDirection(ReferenceDataAdminQuery $query, string $column): string
    {
        return $query->sort === $column && 'asc' === $query->direction ? 'desc' : 'asc';
    }

    private function template(string $name): string
    {
        return 'admin/referentials/'.static::kind()->value.'/'.$name.'.html.twig';
    }

    private function route(string $action): string
    {
        return 'admin_ref_'.static::kind()->singular().'_'.$action;
    }
}
