<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ImportFailure;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Confirmation : seul un lot sans erreur, encore en attente, est applique (en une transaction).
 */
#[Route('/{_locale}/admin/referentials/import/confirm/{id}', name: 'admin_import_confirm', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class ImportConfirmController extends ImportActionController
{
    protected const ACTION = 'confirm';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $batch = $this->batch($id);

        try {
            $this->imports->apply($this->currentUser(), $batch);
            $this->addFlash('success', 'admin.referentials.flash.applied');
        } catch (ImportFailure $failure) {
            $this->addFlash('error', $failure->getErrorCode());
        }

        return $this->toBatch($id);
    }
}
