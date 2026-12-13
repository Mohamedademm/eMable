<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\DelegationImportService;
use App\Admin\Referentials\Application\ImportFailure;
use App\Admin\Referentials\Domain\ImportBatch;
use App\Admin\Shell\Ui\AdminController;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Base des ecritures de l'import (L3-h) : un controleur PAR action, donc un jeton CSRF propre a l'action ET au lot
 * (`admin_import_<action>_<id>`). Les regles vivent dans DelegationImportService.
 */
abstract class ImportActionController extends AdminController
{
    protected const ACTION = '';

    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        protected readonly DelegationImportService $imports,
    ) {
    }

    public static function csrfTokenId(string $key): string
    {
        return 'admin_import_'.static::ACTION.'_'.$key;
    }

    protected function batch(string $id): ImportBatch
    {
        $batch = $this->entityManager->find(ImportBatch::class, $id);
        if (!$batch instanceof ImportBatch) {
            throw $this->createNotFoundException();
        }

        return $batch;
    }

    protected function toBatch(string $id): RedirectResponse
    {
        return $this->redirectToRoute('admin_import_batch', ['id' => $id]);
    }

    /**
     * Quota depasse : 429 avec Retry-After (sinon refus metier = message).
     */
    protected function tooManyRequests(ImportFailure $failure): TooManyRequestsHttpException
    {
        return new TooManyRequestsHttpException($failure->retryAfter(), 'Too many imports.');
    }
}
