<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Referentials;

use App\Admin\Referentials\Application\DelegationCsvAnalyzer;
use App\Admin\Referentials\Application\DelegationImportService;
use App\Admin\Referentials\Application\ImportFailure;
use App\Admin\Referentials\Application\ImportReportWriter;
use App\Admin\Referentials\Domain\ImportBatch;
use App\Admin\Referentials\Domain\ImportError;
use App\Admin\Referentials\Domain\ImportStatus;
use App\Identity\Domain\User;
use App\Property\Domain\ReferenceId;
use App\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * L3-h : import des delegations (apercu -> validation -> confirmation). Base de TEST (transaction annulee), donnees
 * fictives, fichiers temporaires supprimes en fin de test.
 */
final class DelegationImportTest extends DatabaseTestCase
{
    private const HEADER = "region_code,city_code,name_fr,name_ar,name_en\n";

    private User $admin;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->newUser('import-admin');
        $this->admin->grantPlatformRole('ROLE_ADMIN');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testReplayingTheSameFileCreatesNoDuplicate(): void
    {
        $csv = self::HEADER."TN-11,test-delegation-a,Alpha,ألفا,Alpha\nTN-12,test-delegation-b,Beta,بيتا,Beta\n";
        $before = $this->cityCount();
        $untouched = $this->connection->fetchAssociative("SELECT * FROM city WHERE code = 'tunis-ville'");

        $first = $this->preview($csv);
        self::assertSame(ImportStatus::Previewed, $first->getStatus());
        self::assertSame([2, 2, 0, 0, 0], [$first->getTotalRows(), $first->getNewRows(), $first->getUpdatedRows(), $first->getUnchangedRows(), $first->getErrorCount()]);
        self::assertSame($before, $this->cityCount(), 'L\'apercu n\'ecrit rien dans les referentiels.');

        self::assertSame(['new' => 2, 'updated' => 0, 'unchanged' => 0], $this->service()->apply($this->admin, $first));
        self::assertSame($before + 2, $this->cityCount());
        self::assertNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$first->getId()->toRfc4122()]), 'Le fichier est efface apres application.');

        // Meme fichier rejoue : aucune ligne nouvelle, aucun doublon, identifiants deterministes.
        $second = $this->preview($csv);
        self::assertSame([0, 0, 2], [$second->getNewRows(), $second->getUpdatedRows(), $second->getUnchangedRows()]);
        self::assertSame(['new' => 0, 'updated' => 0, 'unchanged' => 2], $this->service()->apply($this->admin, $second));
        self::assertSame($before + 2, $this->cityCount());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM (SELECT code FROM city GROUP BY code HAVING COUNT(*) > 1) d'));
        self::assertSame(ReferenceId::for('city', 'test-delegation-a')->toRfc4122(), $this->connection->fetchOne("SELECT id FROM city WHERE code = 'test-delegation-a'"));

        // Un nom corrige est une MISE A JOUR du meme enregistrement (meme identifiant).
        $third = $this->preview(str_replace('Alpha,ألفا,Alpha', 'Alpha 2,ألفا,Alpha 2', $csv));
        self::assertSame([0, 1, 1], [$third->getNewRows(), $third->getUpdatedRows(), $third->getUnchangedRows()]);
        $this->service()->apply($this->admin, $third);
        self::assertSame($before + 2, $this->cityCount());
        self::assertSame('Alpha 2', $this->connection->fetchOne("SELECT name_fr FROM city WHERE code = 'test-delegation-a'"));

        // Les villes absentes du fichier ne sont jamais touchees.
        self::assertSame($untouched, $this->connection->fetchAssociative("SELECT * FROM city WHERE code = 'tunis-ville'"));
        self::assertSame(3, $this->countAudit('admin.import.applied'));
    }

    public function testInvalidRowsAreReportedAndNothingIsCommittedForAnInvalidBatch(): void
    {
        $csv = self::HEADER
            ."TN-11,test-ok-1,Valide,صالح,Valid\n"            // 2 : valide
            ."TN-99,test-bad-region,X,X,X\n"                   // 3 : gouvernorat inconnu
            ."TN-11,test-ok-1,Doublon,X,X\n"                   // 4 : code deja vu dans le fichier
            ."TN-11,test-no-ar,Nom,,Name\n"                    // 5 : nom arabe manquant
            ."TN-11,test-columns,Nom\n"                        // 6 : nombre de colonnes
            ."TN-11,Bad Code!,Nom,X,X\n"                       // 7 : code invalide
            ."TN-11,test-control,No\x07m,X,X\n"                // 8 : caractere de controle
            .'TN-11,test-long,'.str_repeat('a', 161).",X,X\n"; // 9 : nom trop long

        $batch = $this->preview($csv);

        self::assertSame(ImportStatus::Invalid, $batch->getStatus());
        self::assertSame(7, $batch->getErrorCount());
        $errors = [];
        foreach ($this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]) as $error) {
            $errors[$error->getLineNumber()] = $error->getErrorCode();
        }
        ksort($errors);
        self::assertSame([
            3 => 'row.unknown_region',
            4 => 'row.duplicate_code',
            5 => 'row.missing_name',
            6 => 'row.column_count',
            7 => 'row.invalid_code',
            8 => 'row.invalid_characters',
            9 => 'row.name_too_long',
        ], $errors);
        self::assertNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$batch->getId()->toRfc4122()]));

        $before = $this->cityCount();
        try {
            $this->service()->apply($this->admin, $batch);
            self::fail('Un lot invalide ne doit jamais etre confirmable.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.not_confirmable', $failure->getErrorCode());
        }
        self::assertSame($before, $this->cityCount(), 'Aucune ligne, pas meme la valide, n\'est ecrite.');
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code = 'test-ok-1'"));
        self::assertSame(0, $this->countAudit('admin.import.applied'));
    }

    public function testFormulaCellsAreNeutralisedInTheErrorReport(): void
    {
        $csv = self::HEADER
            ."=cmd|'/C calc'!A0,test-formula,Nom,X,X\n"
            ."TN-11,-evil,Nom,X,X\n"
            ."TN-11,test-at,@SUM(1+1),X,X\n"
            .'TN-11,test-long,'.str_repeat('a', 161).",X,X\n";
        $batch = $this->preview($csv);
        self::assertSame(ImportStatus::Invalid, $batch->getStatus());

        $errors = $this->em->getRepository(ImportError::class)->findBy(['batch' => $batch], ['lineNumber' => 'ASC']);
        $report = (new ImportReportWriter())->write($errors);

        self::assertStringStartsWith("\xEF\xBB\xBF", $report);
        $lines = array_filter(explode("\n", substr($report, 3)), static fn (string $l): bool => '' !== trim($l));
        self::assertGreaterThanOrEqual(3, \count($lines));
        $seenFormula = 0;
        foreach ($lines as $line) {
            foreach (str_getcsv(rtrim($line, "\r"), ',', '"', '') as $cell) {
                self::assertDoesNotMatchRegularExpression('/\A[=+\-@\t\r]/', (string) $cell, 'Cellule non neutralisee : '.$cell);
                if (str_contains((string) $cell, '=cmd') || str_starts_with((string) $cell, "'-evil")) {
                    self::assertStringStartsWith("'", (string) $cell);
                    ++$seenFormula;
                }
            }
        }
        self::assertSame(2, $seenFormula, 'Les deux valeurs dangereuses du fichier apparaissent, neutralisees.');
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'extension renommee (xlsx)' => ['delegations.xlsx', self::HEADER."TN-11,test-x,A,B,C\n", 'file.bad_extension', 0];
        yield 'extension double (.csv.exe)' => ['delegations.csv.exe', self::HEADER."TN-11,test-x,A,B,C\n", 'file.bad_extension', 0];
        yield 'archive zip renommee en .csv' => ['delegations.csv', "PK\x03\x04\x14\x00\x00\x00\x08\x00".str_repeat("\x00\xff", 40), 'file.binary', 0];
        yield 'image png renommee en .csv' => ['delegations.csv', "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR".str_repeat("\x00", 30), 'file.binary', 0];
        yield 'fichier vide' => ['delegations.csv', '', 'file.empty', 0];
        yield 'en-tete different' => ['delegations.csv', "code,nom\nTN-11,x\n", 'file.header_mismatch', 1];
        yield 'aucune ligne de donnees' => ['delegations.csv', self::HEADER, 'file.no_rows', 2];
        yield 'encodage invalide (latin-1)' => ['delegations.csv', self::HEADER."TN-11,test-latin,Caf\xE9,X,X\n", 'row.invalid_encoding', 2];
    }

    #[DataProvider('refusedFiles')]
    public function testFilesThatAreNotValidDelegationCsvAreRefusedWithAReport(string $name, string $content, string $code, int $line): void
    {
        $before = $this->cityCount();
        $batch = $this->preview($content, $name);

        self::assertSame(ImportStatus::Invalid, $batch->getStatus());
        $codes = [];
        foreach ($this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]) as $error) {
            $codes[$error->getErrorCode()] = $error->getLineNumber();
        }
        self::assertArrayHasKey($code, $codes, 'Erreurs : '.json_encode($codes));
        self::assertSame($line, $codes[$code]);
        self::assertGreaterThanOrEqual(1, $batch->getErrorCount());
        self::assertSame($before, $this->cityCount());
        $this->expectException(ImportFailure::class);
        $this->service()->apply($this->admin, $batch);
    }

    public function testRowLimitFileSizeLimitAndUploadErrorsAreEnforced(): void
    {
        // 5 000 lignes : accepte. 5 001 : refuse, ligne fautive = 5 002 (l'en-tete est la ligne 1).
        $rows = static function (int $count): string {
            $csv = self::HEADER;
            for ($i = 1; $i <= $count; ++$i) {
                $csv .= \sprintf("TN-11,bulk-%05d,Ville %d,مدينة %d,City %d\n", $i, $i, $i, $i);
            }

            return $csv;
        };
        $limit = DelegationCsvAnalyzer::MAX_ROWS;
        $ok = $this->preview($rows($limit));
        self::assertSame(ImportStatus::Previewed, $ok->getStatus());
        self::assertSame($limit, $ok->getNewRows());

        $tooMany = $this->preview($rows($limit + 1));
        self::assertSame(ImportStatus::Invalid, $tooMany->getStatus());
        $error = $this->em->getRepository(ImportError::class)->findOneBy(['batch' => $tooMany]);
        self::assertSame(['file.too_many_rows', $limit + 2], [$error?->getErrorCode(), $error?->getLineNumber()]);

        // 2 Mo = 2 097 152 octets : un octet de plus est refuse, sans etre lu ni analyse.
        $big = $this->preview(self::HEADER.str_repeat('x', DelegationImportService::MAX_BYTES + 1 - \strlen(self::HEADER)));
        self::assertSame(ImportStatus::Invalid, $big->getStatus());
        $errors = $this->em->getRepository(ImportError::class)->findBy(['batch' => $big]);
        self::assertCount(1, $errors);
        self::assertSame(['file.too_large', 0], [$errors[0]->getErrorCode(), $errors[0]->getLineNumber()]);

        // Limite du serveur / echec d'envoi signales par PHP.
        $path = $this->tempFile('whatever');
        $iniSize = $this->service()->preview($this->admin, 'delegations.csv', $path, \UPLOAD_ERR_INI_SIZE);
        self::assertSame('file.too_large', $this->em->getRepository(ImportError::class)->findOneBy(['batch' => $iniSize])?->getErrorCode());
        $partial = $this->service()->preview($this->admin, 'delegations.csv', $path, \UPLOAD_ERR_PARTIAL);
        self::assertSame('file.upload_failed', $this->em->getRepository(ImportError::class)->findOneBy(['batch' => $partial])?->getErrorCode());
    }

    public function testByteOrderMarkAndWindowsLineEndingsAreAccepted(): void
    {
        $batch = $this->preview("\xEF\xBB\xBF".str_replace("\n", "\r\n", self::HEADER."TN-11,test-bom,Nom,اسم,Name\n"));

        self::assertSame(ImportStatus::Previewed, $batch->getStatus());
        self::assertSame(1, $batch->getNewRows());
    }

    public function testACityCodeCannotMoveToAnotherGovernorate(): void
    {
        $batch = $this->preview(self::HEADER."TN-12,tunis-ville,Tunis,تونس,Tunis\n");

        self::assertSame(ImportStatus::Invalid, $batch->getStatus());
        self::assertSame('row.region_mismatch', $this->em->getRepository(ImportError::class)->findOneBy(['batch' => $batch])?->getErrorCode());
    }

    public function testABatchOutdatedByAConcurrentChangeIsRefusedAtConfirmation(): void
    {
        $batch = $this->preview(self::HEADER."TN-11,test-stale-a,A,A,A\nTN-11,test-stale-b,B,B,B\n");
        self::assertSame(ImportStatus::Previewed, $batch->getStatus());

        // Entre l'apercu et la confirmation, une autre source cree test-stale-b dans un autre gouvernorat.
        $this->connection->executeStatement(
            'INSERT INTO city (id, region_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?)',
            [ReferenceId::for('city', 'test-stale-b')->toRfc4122(), ReferenceId::for('region', 'TN-12')->toRfc4122(), 'test-stale-b', 'B', 'B', 'B'],
        );

        try {
            $this->service()->apply($this->admin, $batch);
            self::fail('Un lot perime ne doit pas etre applique.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.stale', $failure->getErrorCode());
        }
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code = 'test-stale-a'"), 'Rien n\'est ecrit.');
        self::assertSame(ImportStatus::Previewed->value, $this->connection->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$batch->getId()->toRfc4122()]));
    }

    public function testABatchIsAppliedOnlyOnce(): void
    {
        $batch = $this->preview(self::HEADER."TN-11,test-once,A,A,A\n");
        $this->service()->apply($this->admin, $batch);

        try {
            $this->service()->apply($this->admin, $batch);
            self::fail('Un lot deja applique ne se confirme pas deux fois.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.not_confirmable', $failure->getErrorCode());
        }
        self::assertSame(1, $this->countAudit('admin.import.applied'));

        $cancelled = $this->preview(self::HEADER."TN-11,test-cancel,A,A,A\n");
        $this->service()->cancel($this->admin, $cancelled);
        self::assertSame(ImportStatus::Cancelled, $cancelled->getStatus());
        $this->expectException(ImportFailure::class);
        $this->service()->apply($this->admin, $cancelled);
    }

    public function testUploadsAreLimitedPerUserAndPerHour(): void
    {
        for ($i = 0; $i < DelegationImportService::UPLOADS_PER_HOUR; ++$i) {
            $this->preview(self::HEADER."TN-11,test-quota-{$i},A,A,A\n");
        }

        try {
            $this->preview(self::HEADER."TN-11,test-quota-x,A,A,A\n");
            self::fail('Le quota d\'envois doit s\'appliquer.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.quota', $failure->getErrorCode());
            self::assertGreaterThan(0, $failure->retryAfter());
            self::assertLessThanOrEqual(3600, $failure->retryAfter());
        }
    }

    public function testBatchLabelNeverKeepsAPathOrMarkup(): void
    {
        $batch = $this->preview(self::HEADER."TN-11,test-label,A,A,A\n", '..\\..\\etc\\<img src=x onerror=alert(1)>.csv');

        self::assertSame('_img src_x onerror_alert_1__.csv', $batch->getFileName());
        self::assertStringNotContainsString('<', $batch->getFileName());
        self::assertStringNotContainsString('/', $batch->getFileName());
        self::assertStringNotContainsString('\\', $batch->getFileName());
    }

    public function testNamesStartingWithAFormulaCharacterAreRefusedAtAnalysis(): void
    {
        $csv = self::HEADER
            ."TN-11,test-eq,=cmd|' /C calc'!A0,X,X\n"          // 2
            ."TN-11,test-plus,X,+1+1,X\n"                        // 3
            ."TN-11,test-minus,X,X,-2\n"                         // 4
            ."TN-11,test-at,@SUM(A1),X,X\n"                      // 5
            ."TN-11,test-spaces,  =HYPERLINK(\"x\"),X,X\n"       // 6 : espaces puis =
            ."TN-11,test-nbsp,\u{00A0}\u{00A0}+1,X,X\n"           // 7 : espaces insecables puis +
            ."TN-11,test-zw,\u{200B}=1,X,X\n"                    // 8 : caractere invisible puis =
            ."TN-11,test-wide,X,X,\u{FF1D}1\n"                   // 9 : = pleine chasse
            ."TN-11,test-fine,Beni-Khalled,بني خلاد,Beni Khalled\n"; // 10 : trait d'union INTERIEUR : valide

        $batch = $this->preview($csv);

        self::assertSame(ImportStatus::Invalid, $batch->getStatus());
        $errors = [];
        foreach ($this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]) as $error) {
            $errors[$error->getLineNumber()] = $error->getErrorCode();
        }
        ksort($errors);
        self::assertSame([2 => 'row.formula_prefix', 3 => 'row.formula_prefix', 4 => 'row.formula_prefix', 5 => 'row.formula_prefix', 6 => 'row.formula_prefix', 7 => 'row.formula_prefix', 8 => 'row.formula_prefix', 9 => 'row.formula_prefix'], $errors);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code LIKE 'test-%'"), 'Rien n\'est ecrit.');

        // Temoin : sans nom a prefixe de formule, le meme fichier est confirmable (le trait d'union interieur reste permis).
        $ok = $this->preview(self::HEADER."TN-11,test-fine,Beni-Khalled,بني خلاد,Beni Khalled\n");
        self::assertSame(ImportStatus::Previewed, $ok->getStatus());
    }

    public function testFaultyValuesAreSanitisedBeforeStorageAndExport(): void
    {
        $csv = self::HEADER
            ."TN-11,test-ctl,No\x07m\u{202E}evil,X,X\n"           // 2 : controle + bidi dans un nom
            ."TN-11,test-cols,\u{202E}a\x1Bb\n"                    // 3 : mauvais nombre de colonnes, valeur brute avec bidi et ESC
            ."\u{2066}TN-99,test-region,X,X,X\n";                  // 4 : region inconnue avec isolat bidi en tete

        $batch = $this->preview($csv);
        self::assertSame(ImportStatus::Invalid, $batch->getStatus());

        $stored = $this->connection->fetchFirstColumn('SELECT value FROM import_error WHERE batch_id = ? AND value IS NOT NULL', [$batch->getId()->toRfc4122()]);
        self::assertNotSame([], $stored);
        foreach ($stored as $value) {
            self::assertSame(0, preg_match('~[\p{Cc}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u', (string) $value), 'Valeur stockee non assainie : '.json_encode($value));
        }
        self::assertContains('Nomevil', array_map(static fn ($v): string => (string) $v, $stored), 'Seuls les caracteres dangereux sont retires.');

        $report = (new ImportReportWriter())->write($this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]), $batch->getErrorCount());
        self::assertSame(0, preg_match('~[\x00-\x08\x0B\x0C\x0E-\x1F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u', $report), 'Rapport non assaini.');
    }

    public function testACityIdAlreadyHeldByAnotherCodeIsDetectedAtAnalysisNotAt500(): void
    {
        // Une ville d'un AUTRE code occupe l'identifiant deterministe de « test-collide » : l'insertion violerait la cle primaire.
        $this->connection->executeStatement(
            'INSERT INTO city (id, region_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?)',
            [ReferenceId::for('city', 'test-collide')->toRfc4122(), ReferenceId::for('region', 'TN-11')->toRfc4122(), 'test-squatter', 'S', 'S', 'S'],
        );

        $batch = $this->preview(self::HEADER."TN-11,test-fine-a,A,A,A\nTN-11,test-collide,B,B,B\n");

        self::assertSame(ImportStatus::Invalid, $batch->getStatus());
        $errors = $this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]);
        self::assertCount(1, $errors);
        self::assertSame([3, 'row.id_collision', 'city_code'], [$errors[0]->getLineNumber(), $errors[0]->getErrorCode(), $errors[0]->getField()]);
        try {
            $this->service()->apply($this->admin, $batch);
            self::fail('Un lot en collision ne se confirme jamais.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.not_confirmable', $failure->getErrorCode());
        }
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code = 'test-fine-a'"));
    }

    public function testTheCsvReportStatesThatTheErrorListIsTruncated(): void
    {
        $csv = self::HEADER;
        for ($i = 1; $i <= 250; ++$i) {
            $csv .= "TN-99,test-many-{$i},X,X,X\n";
        }

        $batch = $this->preview($csv);

        self::assertSame(250, $batch->getErrorCount());
        $kept = $this->em->getRepository(ImportError::class)->findBy(['batch' => $batch]);
        self::assertCount(200, $kept);
        $report = (new ImportReportWriter())->write($kept, $batch->getErrorCount());
        $lines = array_values(array_filter(explode("\n", trim($report)), static fn (string $l): bool => '' !== $l));
        self::assertCount(1 + 200 + 1, $lines, 'En-tete + 200 erreurs + 1 ligne de troncature.');
        self::assertSame('0,,report.truncated,200/250', rtrim((string) end($lines), "\r"));

        // Rapport complet : aucune ligne de troncature.
        $complete = (new ImportReportWriter())->write(\array_slice($kept, 0, 3), 3);
        self::assertStringNotContainsString('report.truncated', $complete);
    }

    public function testAFailureInTheMiddleOfApplyRollsEverythingBack(): void
    {
        // Le 2e INSERT echoue (declencheur de test, DDL transactionnel annule en fin de test) apres que le 1er a reussi.
        $this->connection->executeStatement(
            'CREATE FUNCTION test_import_boom() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.code = \'test-boom\' THEN RAISE EXCEPTION \'boom\'; END IF; RETURN NEW; END $$',
        );
        $this->connection->executeStatement('CREATE TRIGGER test_import_boom BEFORE INSERT ON city FOR EACH ROW EXECUTE FUNCTION test_import_boom()');

        $batch = $this->preview(self::HEADER."TN-11,test-first,A,A,A\nTN-11,test-boom,B,B,B\nTN-11,test-third,C,C,C\n");
        self::assertSame(ImportStatus::Previewed, $batch->getStatus());
        $batchId = $batch->getId()->toRfc4122();
        $auditBefore = $this->countAudit('admin.import.applied');

        try {
            $this->service()->apply($this->admin, $batch);
            self::fail('Le declencheur doit faire echouer l\'ecriture.');
        } catch (\Doctrine\DBAL\Exception $failure) {
            self::assertStringContainsString('boom', $failure->getMessage());
        }

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code IN ('test-first', 'test-boom', 'test-third')"), 'Aucune ville ecrite : retour arriere total.');
        self::assertSame(ImportStatus::Previewed->value, $this->connection->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$batchId]));
        self::assertNotNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$batchId]), 'Le lot reste confirmable : son fichier est conserve.');
        self::assertNull($this->connection->fetchOne('SELECT applied_at FROM import_batch WHERE id = ?', [$batchId]));
        self::assertSame($auditBefore, $this->countAudit('admin.import.applied'), 'Aucun audit « applique ».');
    }

    public function testAnExpiredPreviewIsPurgedAndNoLongerConfirmable(): void
    {
        $stale = $this->preview(self::HEADER."TN-11,test-stale-1,A,A,A\n");
        $fresh = $this->preview(self::HEADER."TN-11,test-fresh-1,A,A,A\n");
        $old = (new \DateTimeImmutable())->modify('-'.(DelegationImportService::PREVIEW_TTL_SECONDS + 3600).' seconds')->format('Y-m-d H:i:s');
        $this->connection->executeStatement('UPDATE import_batch SET created_at = ? WHERE id = ?', [$old, $stale->getId()->toRfc4122()]);
        self::assertNotNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$stale->getId()->toRfc4122()]));

        // Un nouvel envoi purge opportunistement les apercus abandonnes.
        $this->preview(self::HEADER."TN-11,test-fresh-2,A,A,A\n");
        self::assertNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$stale->getId()->toRfc4122()]), 'Fichier d\'un apercu expire purge.');
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM import_batch WHERE id = ?', [$stale->getId()->toRfc4122()]));
        self::assertNotNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$fresh->getId()->toRfc4122()]), 'Un apercu recent est conserve.');
        self::assertSame(1, $this->countAudit('admin.import.expired'));

        // Confirmation d'un apercu qui expire ENTRE l'affichage et le clic : refusee, fichier purge.
        $late = $this->preview(self::HEADER."TN-11,test-late-1,A,A,A\n");
        $this->connection->executeStatement('UPDATE import_batch SET created_at = ? WHERE id = ?', [$old, $late->getId()->toRfc4122()]);
        try {
            $this->service()->apply($this->admin, $late);
            self::fail('Un apercu expire ne se confirme pas.');
        } catch (ImportFailure $failure) {
            self::assertSame('admin.referentials.error.not_confirmable', $failure->getErrorCode());
        }
        self::assertNull($this->connection->fetchOne('SELECT payload FROM import_batch WHERE id = ?', [$late->getId()->toRfc4122()]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM city WHERE code = 'test-late-1'"));
    }

    // --- Aides ------------------------------------------------------------------------------

    private function service(): DelegationImportService
    {
        return self::getContainer()->get(DelegationImportService::class);
    }

    private function preview(string $content, string $name = 'delegations.csv'): ImportBatch
    {
        return $this->service()->preview($this->admin, $name, $this->tempFile($content));
    }

    private function tempFile(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'emable-import-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    private function cityCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM city');
    }

    private function countAudit(string $action): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$action]);
    }
}
