<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\DelegationAnalysis;
use App\Admin\Referentials\Application\DelegationCsvAnalyzer;
use App\Admin\Referentials\Application\DelegationImportService;
use App\Admin\Referentials\Application\ImportReportWriter;
use App\Admin\Referentials\Domain\ImportBatch;
use App\Admin\Referentials\Domain\ImportError;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Consultation de l'import des delegations (L3-h) : liste des lots, apercu d'un lot (comptes, erreurs par ligne, extrait),
 * rapport d'erreurs en CSV. Lecture seule ; les ecritures sont les controleurs Import*Controller.
 */
#[Route('/{_locale}/admin/referentials/import', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class ImportController extends AdminController
{
    private const SAMPLE_ROWS = 20;
    private const LIST_LIMIT = 20;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DelegationImportService $imports,
        private readonly ImportReportWriter $reports,
    ) {
    }

    #[Route('', name: 'admin_import', methods: ['GET'])]
    public function index(): Response
    {
        $batches = $this->entityManager->getRepository(ImportBatch::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], self::LIST_LIMIT);

        return $this->renderAdmin('admin/referentials/index.html.twig', [
            'batches' => $batches,
            'uploadTokenId' => ImportUploadController::csrfTokenId(),
            'header' => DelegationCsvAnalyzer::HEADER,
            'maxBytes' => DelegationImportService::MAX_BYTES,
            'maxRows' => DelegationCsvAnalyzer::MAX_ROWS,
        ]);
    }

    #[Route('/batch/{id}', name: 'admin_import_batch', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        $batch = $this->batch($id);
        $errors = $this->entityManager->getRepository(ImportError::class)->findBy(['batch' => $batch], ['lineNumber' => 'ASC', 'id' => 'ASC'], DelegationAnalysis::MAX_ERRORS);

        return $this->renderAdmin('admin/referentials/batch.html.twig', [
            'batch' => $batch,
            'errors' => $errors,
            'sample' => $this->imports->sampleRows($batch, self::SAMPLE_ROWS),
            'confirmTokenId' => ImportConfirmController::csrfTokenId($id),
            'cancelTokenId' => ImportCancelController::csrfTokenId($id),
        ]);
    }

    #[Route('/report/{id}', name: 'admin_import_report', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function report(string $id): Response
    {
        $batch = $this->batch($id);
        $errors = $this->entityManager->getRepository(ImportError::class)->findBy(['batch' => $batch], ['lineNumber' => 'ASC', 'id' => 'ASC'], DelegationAnalysis::MAX_ERRORS);

        return new Response($this->reports->write($errors, $batch->getErrorCount()), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="import-report.csv"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function batch(string $id): ImportBatch
    {
        $batch = $this->entityManager->find(ImportBatch::class, $id);
        if (!$batch instanceof ImportBatch) {
            throw $this->createNotFoundException();
        }

        return $batch;
    }
}
