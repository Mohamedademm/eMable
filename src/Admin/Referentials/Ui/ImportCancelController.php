<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ImportFailure;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/{_locale}/admin/referentials/import/cancel/{id}', name: 'admin_import_cancel', requirements: ['_locale' => self::LOCALES, 'id' => self::UUID], methods: ['POST'])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class ImportCancelController extends ImportActionController
{
    protected const ACTION = 'cancel';

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId($id));
        $batch = $this->batch($id);

        try {
            $this->imports->cancel($this->currentUser(), $batch);
            $this->addFlash('success', 'admin.referentials.flash.cancelled');
        } catch (ImportFailure $failure) {
            $this->addFlash('error', $failure->getErrorCode());
        }

        return $this->toBatch($id);
    }
}
