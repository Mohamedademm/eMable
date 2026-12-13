<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ImportFailure;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Depot du fichier : jamais d'ecriture dans les referentiels, seulement un lot d'APERCU (validation puis confirmation).
 */
#[Route('/{_locale}/admin/referentials/import', name: 'admin_import_upload', requirements: ['_locale' => self::LOCALES], methods: ['POST'])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class ImportUploadController extends ImportActionController
{
    protected const ACTION = 'upload';

    public static function csrfTokenId(string $key = 'import'): string
    {
        return 'admin_import_upload';
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $this->assertCsrf($request, self::csrfTokenId());
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            $this->addFlash('error', 'admin.referentials.error.no_file');

            return $this->redirectToRoute('admin_import');
        }

        try {
            $batch = $this->imports->preview($this->currentUser(), $file->getClientOriginalName(), $file->getPathname(), $file->getError());
        } catch (ImportFailure $failure) {
            throw $this->tooManyRequests($failure);
        }

        return $this->toBatch($batch->getId()->toRfc4122());
    }
}
