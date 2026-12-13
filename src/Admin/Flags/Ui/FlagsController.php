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
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Ecran des drapeaux de fonctionnalite (L3-j) : liste des cles declarees, regles par portee, modification auditee.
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

        return $this->renderAdmin('admin/flags/index.html.twig', ['rows' => $rows, 'scopes' => FlagScope::cases()]);
    }

    #[Route('/{key}', name: 'admin_flag_set', requirements: ['key' => '[a-z][a-z0-9_]{0,59}'], methods: ['POST'])]
    public function set(Request $request, string $key): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($key));

        try {
            $scope = FlagScope::tryFrom($request->request->getString('scope', FlagScope::Global->value)) ?? throw FeatureFlagError::invalidScope();
            $this->flags->set(
                $key,
                '1' === $request->request->getString('enabled'),
                $scope,
                $request->request->getString('scope_value'),
                $this->currentUser()->getId(),
            );
            $this->addFlash('success', 'admin.flags.saved');
        } catch (FeatureFlagError $error) {
            $this->addFlash('error', $error->getErrorCode());
        }

        return $this->redirectToRoute('admin_flags');
    }
}
