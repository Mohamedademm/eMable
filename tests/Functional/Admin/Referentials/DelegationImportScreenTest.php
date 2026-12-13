<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Referentials;

use App\Admin\Referentials\Ui\ImportConfirmController;
use App\Admin\Referentials\Ui\ImportUploadController;
use App\Identity\Domain\RoleCatalog;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * L3-h : ecrans d'import des delegations (corps de page verifies, pas seulement les codes HTTP).
 */
final class DelegationImportScreenTest extends AdminWebTestCase
{
    private const HEADER = "region_code,city_code,name_fr,name_ar,name_en\n";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testPreviewThenConfirmWritesTheCitiesAndTheBodyShowsEveryStep(): void
    {
        $this->loginAs($this->createPlatformUser('import.admin.flow@example.test', [RoleCatalog::ROLE_ADMIN]));
        $page = $this->client->request('GET', '/fr/admin/referentials/import');
        self::assertResponseIsSuccessful();
        self::assertSame('region_code,city_code,name_fr,name_ar,name_en', $page->filter('#admin-import-header')->text());
        self::assertCount(1, $page->filter('form#form-import-upload input[type="file"][name="file"]'));
        self::assertCount(1, $page->filter('#admin-import-empty'));

        $csv = self::HEADER."TN-11,screen-city-a,Ville A,مدينة أ,City A\nTN-12,screen-city-b,Ville B,مدينة ب,City B\n";
        $before = $this->countRows('SELECT COUNT(*) FROM city');
        $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $this->csrfToken(ImportUploadController::csrfTokenId())], ['file' => $this->upload($csv)]);
        self::assertResponseRedirects();
        $batchUrl = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/fr/admin/referentials/import/batch/[0-9a-f-]{36}$#', $batchUrl);
        self::assertSame($before, $this->countRows('SELECT COUNT(*) FROM city'), 'L\'apercu n\'ecrit pas.');

        $crawler = $this->client->request('GET', $batchUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('previewed', $crawler->filter('#admin-batch-summary')->attr('data-status'));
        self::assertSame(['2', '2', '0', '0', '0'], [
            $crawler->filter('#batch-total')->text(), $crawler->filter('#batch-new')->text(), $crawler->filter('#batch-updated')->text(),
            $crawler->filter('#batch-unchanged')->text(), $crawler->filter('#batch-errors')->text(),
        ]);
        self::assertCount(2, $crawler->filter('#admin-batch-sample tbody tr[data-effect="new"]'));
        self::assertStringContainsString('screen-city-a', $crawler->filter('#admin-batch-sample')->text());
        self::assertCount(0, $crawler->filter('#admin-batch-errors'));
        $this->assertNoInlineCode((string) $this->client->getResponse()->getContent(), 'apercu du lot');

        $this->submitForm($crawler, '#form-import-confirm');
        self::assertResponseRedirects($batchUrl);
        $after = $this->client->followRedirect();
        self::assertCount(1, $after->filter('.alert--success'));
        self::assertSame('applied', $after->filter('#admin-batch-summary')->attr('data-status'));
        self::assertCount(0, $after->filter('#form-import-confirm'), 'Plus de confirmation possible apres application.');
        self::assertSame($before + 2, $this->countRows('SELECT COUNT(*) FROM city'));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.import.applied'"));

        // La liste des lots montre le lot applique.
        $list = $this->client->request('GET', '/fr/admin/referentials/import');
        self::assertCount(1, $list->filter('#admin-import-batches tbody tr[data-status="applied"]'));
    }

    public function testAnInvalidFileShowsTheLineErrorsEscapedAndAFormulaSafeReport(): void
    {
        $this->loginAs($this->createPlatformUser('import.admin.errors@example.test', [RoleCatalog::ROLE_ADMIN]));
        $this->client->request('GET', '/fr/admin/referentials/import');
        $csv = self::HEADER
            ."TN-11,screen-ok,Valide,صالح,Valid\n"
            ."TN-99,<img src=x onerror=alert(1)>,X,X,X\n"
            ."=HYPERLINK(\"http://evil.example\"),screen-formula,X,X,X\n";
        $before = $this->countRows('SELECT COUNT(*) FROM city');
        $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $this->csrfToken(ImportUploadController::csrfTokenId())], ['file' => $this->upload($csv)]);
        $batchUrl = (string) $this->client->getResponse()->headers->get('Location');

        $crawler = $this->client->request('GET', $batchUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('invalid', $crawler->filter('#admin-batch-summary')->attr('data-status'));
        self::assertSame('3', $crawler->filter('#batch-errors')->text());
        self::assertCount(0, $crawler->filter('#form-import-confirm'), 'Un lot invalide n\'a pas de bouton de confirmation.');
        self::assertCount(1, $crawler->filter('#batch-refused'));
        $rows = $crawler->filter('#admin-batch-errors tbody tr');
        self::assertCount(3, $rows);
        self::assertSame([['3', 'row.unknown_region'], ['3', 'row.invalid_code'], ['4', 'row.invalid_code']], $rows->each(static fn ($row): array => [(string) $row->attr('data-line'), (string) $row->attr('data-error')]));

        // Le balisage du fichier est echappe a l'affichage (XSS stocke).
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
        $this->assertNoInlineCode($body, 'lot invalide');

        // Rapport CSV : telechargement, en-tetes sures, formule neutralisee.
        $this->client->click($crawler->filter('#link-report')->link());
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $content = (string) $response->getContent();
        self::assertStringContainsString("'=HYPERLINK", $content);
        self::assertDoesNotMatchRegularExpression('/(^|,|\n)"?=HYPERLINK/', $content, 'La formule ne commence aucune cellule.');

        self::assertSame($before, $this->countRows('SELECT COUNT(*) FROM city'));
    }

    public function testUploadAndConfirmationNeedAValidCsrfTokenAndAFile(): void
    {
        $this->loginAs($this->createPlatformUser('import.admin.csrf@example.test', [RoleCatalog::ROLE_ADMIN]));
        $this->client->request('GET', '/fr/admin/referentials/import');

        // Envoi sans jeton ou avec un jeton d'une autre action : 403, aucun lot cree.
        foreach (['', 'forged', $this->csrfToken('admin_import_confirm_x')] as $bad) {
            $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $bad], ['file' => $this->upload(self::HEADER."TN-11,csrf-city,A,A,A\n")]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM import_batch'));

        // Aucun fichier : message, aucun lot.
        $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $this->csrfToken(ImportUploadController::csrfTokenId())]);
        self::assertResponseRedirects('/fr/admin/referentials/import');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM import_batch'));

        // Confirmation sans jeton valide : 403 et le lot reste en attente, rien n'est ecrit.
        $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $this->csrfToken(ImportUploadController::csrfTokenId())], ['file' => $this->upload(self::HEADER."TN-11,csrf-city,A,A,A\n")]);
        $batchId = (string) $this->connection->fetchOne('SELECT id FROM import_batch');
        foreach (['', 'forged', $this->csrfToken(ImportConfirmController::csrfTokenId('another-batch'))] as $bad) {
            $this->client->request('POST', '/fr/admin/referentials/import/confirm/'.$batchId, ['_token' => $bad]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame('previewed', $this->connection->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$batchId]));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM city WHERE code = 'csrf-city'"));

        // Pas d'ecriture par GET.
        $this->client->request('GET', '/fr/admin/referentials/import/confirm/'.$batchId);
        self::assertResponseStatusCodeSame(405);
    }

    public function testOnlyAdminRolesReachTheImport(): void
    {
        foreach ([RoleCatalog::ROLE_MODERATOR, RoleCatalog::ROLE_SUPPORT] as $role) {
            $this->loginAs($this->createPlatformUser('import.'.strtolower($role).'@example.test', [$role]));
            $this->client->request('GET', '/fr/admin/referentials/import');
            self::assertResponseStatusCodeSame(403, $role);
            $this->client->request('POST', '/fr/admin/referentials/import', ['_token' => $this->csrfToken(ImportUploadController::csrfTokenId())], ['file' => $this->upload(self::HEADER."TN-11,role-city,A,A,A\n")]);
            self::assertResponseStatusCodeSame(403, $role);
        }

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM import_batch'));
    }

    private function upload(string $content, string $name = 'delegations.csv'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'emable-screen-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }
}
