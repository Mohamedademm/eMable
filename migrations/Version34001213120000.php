<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3.C2 (plage 3400-3499) :
 *  - app_user.suspended_at / session_version (L3-g) : suspension d'un compte et revocation des sessions ouvertes ;
 *  - import_batch / import_error (L3-h, cahier §9) : lots d'import de referentiels et rapport d'erreurs par ligne.
 */
final class Version34001213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 3.C2 : suspension de compte, revocation de sessions, lots d\'import et erreurs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD suspended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD session_version INT DEFAULT 0 NOT NULL');

        $this->addSql('CREATE TABLE import_batch (id UUID NOT NULL, status VARCHAR(20) NOT NULL, payload TEXT DEFAULT NULL, total_rows INT DEFAULT 0 NOT NULL, new_rows INT DEFAULT 0 NOT NULL, updated_rows INT DEFAULT 0 NOT NULL, unchanged_rows INT DEFAULT 0 NOT NULL, error_count INT DEFAULT 0 NOT NULL, applied_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, kind VARCHAR(30) NOT NULL, file_name VARCHAR(120) NOT NULL, file_hash VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, uploaded_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_import_batch_created ON import_batch (created_at)');
        $this->addSql('CREATE INDEX idx_import_batch_uploader_time ON import_batch (uploaded_by_id, created_at)');
        $this->addSql('CREATE INDEX IDX_155EFD1AA2B28FE8 ON import_batch (uploaded_by_id)');
        $this->addSql('CREATE TABLE import_error (id UUID NOT NULL, line_number INT NOT NULL, field VARCHAR(40) DEFAULT NULL, error_code VARCHAR(60) NOT NULL, value VARCHAR(200) DEFAULT NULL, batch_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_import_error_batch_line ON import_error (batch_id, line_number)');
        $this->addSql('CREATE INDEX IDX_B08813BFF39EBE7A ON import_error (batch_id)');
        $this->addSql('ALTER TABLE import_batch ADD CONSTRAINT FK_155EFD1AA2B28FE8 FOREIGN KEY (uploaded_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE import_error ADD CONSTRAINT FK_B08813BFF39EBE7A FOREIGN KEY (batch_id) REFERENCES import_batch (id) ON DELETE CASCADE NOT DEFERRABLE');

        // Defense en profondeur : un lot n'a qu'un des quatre etats, et un lot applique ou refuse ne garde jamais le fichier.
        $this->addSql("ALTER TABLE import_batch ADD CONSTRAINT import_batch_status_valid CHECK (status IN ('previewed', 'invalid', 'applied', 'cancelled') AND (status = 'previewed' OR payload IS NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE import_error');
        $this->addSql('DROP TABLE import_batch');
        $this->addSql('ALTER TABLE app_user DROP session_version');
        $this->addSql('ALTER TABLE app_user DROP suspended_at');
    }
}
