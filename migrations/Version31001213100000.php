<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3.A (plage 3100-3199) : socle du back-office.
 *  - feature_flag (L3-j) : regle (cle declaree en code, portee, valeur de portee) ; scope_value = '' pour le global ;
 *    CHECK de coherence portee/valeur (le service les respecte deja : defense en profondeur).
 *  - setting (L3-i) : parametres declares en code, valeur serialisee en texte.
 *  - idx_audit_log_time (L3-k) : pagination par curseur du journal (la table, ses triggers append-only et ses
 *    autres index viennent du Lot 1 et ne sont pas modifies).
 */
final class Version31001213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 3.A : feature_flag, setting, index de pagination de audit_log';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE feature_flag (id UUID NOT NULL, flag_key VARCHAR(100) NOT NULL, scope_type VARCHAR(20) NOT NULL, scope_value VARCHAR(100) NOT NULL, enabled BOOLEAN NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_by UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_feature_flag_rule ON feature_flag (flag_key, scope_type, scope_value)');
        $this->addSql("ALTER TABLE feature_flag ADD CONSTRAINT feature_flag_scope_valid CHECK (scope_type IN ('global', 'role', 'organization', 'country') AND ((scope_type = 'global' AND scope_value = '') OR (scope_type <> 'global' AND scope_value <> '')))");
        $this->addSql("ALTER TABLE feature_flag ADD CONSTRAINT feature_flag_key_valid CHECK (flag_key ~ '^[a-z][a-z0-9_]{0,59}$')");

        $this->addSql('CREATE TABLE setting (setting_key VARCHAR(100) NOT NULL, value TEXT NOT NULL, updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, updated_by UUID DEFAULT NULL, PRIMARY KEY (setting_key))');

        $this->addSql('CREATE INDEX idx_audit_log_time ON audit_log (occurred_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_audit_log_time');
        $this->addSql('DROP TABLE setting');
        $this->addSql('DROP TABLE feature_flag');
    }
}
