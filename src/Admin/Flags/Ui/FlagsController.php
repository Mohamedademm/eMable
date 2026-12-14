<?php

declare(strict_types=1);

namespace App\Admin\Flags\Ui;

use App\Admin\Flags\Application\FeatureFlagCatalog;
use App\Admin\Flags\Application\FeatureFlagError;
use App\Admin\Flags\Application\FeatureFlags;
use App\Admin\Flags\Domain\FlagScope;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Ecran des drapeaux de fonctionnalite (L3-j) : liste des cles declarees, regles par portee, modification auditee.
 *
 * Une portee ou une valeur de portee refusee n'est pas un message generique : l'ecran est reaffiche (422) avec l'erreur
 * AU CHAMP fautif (la portee, ou sa valeur), la saisie conservee et le nom du drapeau. Une cle inconnue reste un message d'ecran.
 */
#[Route('/{_locale}/admin/flags', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminFlagsManage)]
final class FlagsController extends AdminController
{
    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly FeatureFlagCatalog $catalog,
    ) {
    }

    public static function csrfTokenId(string $key): string
    {
        return 'admin_flag_'.$key;
    }

    #[Route('', name: 'admin_flags', methods: ['GET'])]
    public function index(): Response
    {
        return $this->page(null);
    }

    #[Route('/{key}', name: 'admin_flag_set', requirements: ['key' => '[a-z][a-z0-9_]{0,59}'], methods: ['POST'])]
    public function set(Request $request, string $key): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($key));
        $rawScope = $request->request->getString('scope', FlagScope::Global->value);
        $scopeValue = $request->request->getString('scope_value');
        $enabled = '1' === $request->request->getString('enabled');

        try {
            $scope = FlagScope::tryFrom($rawScope) ?? throw FeatureFlagError::invalidScope();
            $this->flags->set($key, $enabled, $scope, $scopeValue, $this->currentUser()->getId());
            $this->addFlash('success', 'admin.flags.saved');
        } catch (FeatureFlagError $error) {
            if ('admin.flags.error.unknown_key' === $error->getErrorCode()) {
                $this->addFlash('error', $error->getErrorCode());

                return $this->redirectToRoute('admin_flags');
            }

            return $this->page([
                'key' => $key,
                'scope' => $rawScope,
                'scope_value' => $scopeValue,
                'enabled' => $enabled,
                // Champ fautif : la portee elle-meme si elle est inconnue, sinon la valeur qui l'accompagne.
                'field' => null === FlagScope::tryFrom($rawScope) ? 'scope' : 'scope_value',
                'error' => $error,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->redirectToRoute('admin_flags');
    }

    /**
     * @param array{key: string, scope: string, scope_value: string, enabled: bool, field: string, error: FeatureFlagError}|null $form saisie refusee (reaffichee au champ)
     */
    private function page(?array $form, int $status = Response::HTTP_OK): Response
    {
        $rules = $this->flags->rules();
        $rows = [];
        foreach ($this->catalog->keys() as $key) {
            $rows[] = [
                'key' => $key,
                'enabled' => $this->flags->isEnabled($key),
                'rules' => $rules[$key] ?? [],
                'csrfTokenId' => self::csrfTokenId($key),
            ];
        }

        return $this->renderAdmin('admin/flags/index.html.twig', ['rows' => $rows, 'scopes' => FlagScope::cases(), 'form' => $form], $status);
    }
}
