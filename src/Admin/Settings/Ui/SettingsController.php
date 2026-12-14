<?php

declare(strict_types=1);

namespace App\Admin\Settings\Ui;

use App\Admin\Settings\Application\SettingError;
use App\Admin\Settings\Application\Settings;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Ecran des parametres (L3-i) : valeurs courantes (jamais celle d'un parametre secret), modification auditee.
 *
 * Une valeur refusee (type, bornes) n'est pas un message generique : l'ecran est reaffiche (422) avec l'erreur AU CHAMP
 * concerne, la saisie conservee (sauf pour un secret) et la plage autorisee. Une cle inconnue reste un message d'ecran.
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
        return $this->page(null);
    }

    #[Route('/{key}', name: 'admin_setting_set', requirements: ['key' => '[a-z][a-z0-9_.]{0,99}'], methods: ['POST'])]
    public function set(Request $request, string $key): Response
    {
        $this->assertCsrf($request, self::csrfTokenId($key));
        $value = $request->request->getString('value');

        try {
            $this->settings->set($key, $value, $this->currentUser()->getId());
            $this->addFlash('success', 'admin.settings.saved');
        } catch (SettingError $error) {
            if ('admin.settings.error.unknown_key' === $error->getErrorCode()) {
                $this->addFlash('error', $error->getErrorCode());

                return $this->redirectToRoute('admin_settings');
            }

            return $this->page(['key' => $key, 'value' => $value, 'error' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->redirectToRoute('admin_settings');
    }

    /**
     * @param array{key: string, value: string, error: SettingError}|null $form saisie refusee (reaffichee au champ)
     */
    private function page(?array $form, int $status = Response::HTTP_OK): Response
    {
        $rows = array_map(
            static fn (array $row): array => $row + ['csrfTokenId' => self::csrfTokenId($row['definition']->key)],
            $this->settings->describeAll(),
        );

        return $this->renderAdmin('admin/settings/index.html.twig', ['rows' => $rows, 'form' => $form], $status);
    }
}
