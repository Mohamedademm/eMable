<?php

declare(strict_types=1);

namespace App\Admin\Settings\Ui;

use App\Admin\Settings\Application\SettingError;
use App\Admin\Settings\Application\Settings;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Ecran des parametres (L3-i) : valeurs courantes (jamais celle d'un parametre secret), modification auditee.
 */
#[Route('/{_locale}/admin/settings', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminSettingsManage)]
final class SettingsController extends AdminController
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public static function csrfTokenId(string $key): string
    {
        return 'admin_setting_'.$key;
    }

    #[Route('', name: 'admin_settings', methods: ['GET'])]
    public function index(): Response
    {
        $rows = array_map(
            static fn (array $row): array => $row + ['csrfTokenId' => self::csrfTokenId($row['definition']->key)],
            $this->settings->describeAll(),
        );

        return $this->renderAdmin('admin/settings/index.html.twig', ['rows' => $rows]);
    }

    #[Route('/{key}', name: 'admin_setting_set', requirements: ['key' => '[a-z][a-z0-9_.]{0,99}'], methods: ['POST'])]
    public function set(Request $request, string $key): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($key));

        try {
            $this->settings->set($key, $request->request->getString('value'), $this->currentUser()->getId());
            $this->addFlash('success', 'admin.settings.saved');
        } catch (SettingError $error) {
            $this->addFlash('error', $error->getErrorCode());
        }

        return $this->redirectToRoute('admin_settings');
    }
}
