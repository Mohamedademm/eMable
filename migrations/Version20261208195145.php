<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 1 : identite, organisations, adhesions, invitations, demandes de reinitialisation de mot de passe,
 * journal d'audit append-only (L1-c) et garde-fou "au moins un owner" par organisation (Lot 2.0).
 *
 * Migration UNIQUE du Lot 1 : les deux migrations initiales ont ete fusionnees (aucune base de production).
 */
final class Version20261208195145 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 1 : identite (app_user, organization, membership, invitation, reset_password_request), audit_log append-only, dernier owner';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_user (id UUID NOT NULL, email VARCHAR(180) NOT NULL, pending_email VARCHAR(180) DEFAULT NULL, password VARCHAR(255) DEFAULT NULL, roles JSON NOT NULL, verified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, locale VARCHAR(5) DEFAULT \'fr\' NOT NULL, display_name VARCHAR(120) DEFAULT NULL, email_notifications BOOLEAN DEFAULT true NOT NULL, totp_secret VARCHAR(255) DEFAULT NULL, totp_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, backup_code_hashes JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_email ON app_user (email)');
        $this->addSql('CREATE TABLE audit_log (id UUID NOT NULL, action VARCHAR(100) NOT NULL, occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, actor_id UUID DEFAULT NULL, organization_id UUID DEFAULT NULL, subject_type VARCHAR(100) DEFAULT NULL, subject_id VARCHAR(64) DEFAULT NULL, context JSONB NOT NULL, ip_address VARCHAR(45) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_audit_log_org_time ON audit_log (organization_id, occurred_at)');
        $this->addSql('CREATE INDEX idx_audit_log_actor_time ON audit_log (actor_id, occurred_at)');
        $this->addSql('CREATE INDEX idx_audit_log_action ON audit_log (action)');
        $this->addSql('CREATE TABLE invitation (id UUID NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, accepted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, email VARCHAR(180) NOT NULL, role VARCHAR(20) NOT NULL, token_hash CHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, organization_id UUID NOT NULL, invited_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_invitation_org ON invitation (organization_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_invitation_token_hash ON invitation (token_hash)');
        $this->addSql('CREATE INDEX IDX_F11D61A2A7B4A7E3 ON invitation (invited_by_id)');
        $this->addSql('CREATE TABLE membership (id UUID NOT NULL, joined_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, role VARCHAR(20) NOT NULL, user_id UUID NOT NULL, organization_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_membership_org ON membership (organization_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_membership_user_org ON membership (user_id, organization_id)');
        $this->addSql('CREATE INDEX IDX_86FFD285A76ED395 ON membership (user_id)');
        $this->addSql('CREATE TABLE organization (id UUID NOT NULL, name VARCHAR(120) NOT NULL, slug VARCHAR(80) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_slug ON organization (slug)');
        $this->addSql('CREATE TABLE reset_password_request (id UUID NOT NULL, selector VARCHAR(20) NOT NULL, hashed_token VARCHAR(100) NOT NULL, requested_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_7CE748AA76ED395 ON reset_password_request (user_id)');
        $this->addSql('ALTER TABLE invitation ADD CONSTRAINT FK_F11D61A232C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE invitation ADD CONSTRAINT FK_F11D61A2A7B4A7E3 FOREIGN KEY (invited_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE membership ADD CONSTRAINT FK_86FFD285A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE membership ADD CONSTRAINT FK_86FFD28532C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE reset_password_request ADD CONSTRAINT FK_7CE748AA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');

        // L1-c : audit_log append-only. Toute modification/suppression (ligne ou TRUNCATE) leve une exception.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION audit_log_prevent_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'audit_log is append-only: % refused', TG_OP;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER audit_log_no_update_delete BEFORE UPDATE OR DELETE ON audit_log FOR EACH ROW EXECUTE FUNCTION audit_log_prevent_mutation()');
        $this->addSql('CREATE TRIGGER audit_log_no_truncate BEFORE TRUNCATE ON audit_log FOR EACH STATEMENT EXECUTE FUNCTION audit_log_prevent_mutation()');

        // Lot 2.0 : une organisation garde TOUJOURS au moins un owner, meme sous acces concurrents.
        // Le verrou de ligne sur l'organisation serialise les retraits / changements de role : le second
        // attend la fin du premier, puis recompte. Une organisation supprimee (cascade) est ignoree.
        // SQLSTATE 23514 (check_violation) : reconnu par l'application (message "dernier owner").
        $this->addSql(<<<'SQL'
            CREATE FUNCTION membership_keep_one_owner() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.role = 'owner' AND (TG_OP = 'DELETE' OR NEW.role <> 'owner' OR NEW.organization_id <> OLD.organization_id) THEN
                    PERFORM 1 FROM organization WHERE id = OLD.organization_id FOR UPDATE;
                    IF FOUND AND NOT EXISTS (SELECT 1 FROM membership WHERE organization_id = OLD.organization_id AND role = 'owner') THEN
                        RAISE EXCEPTION 'organization % must keep at least one owner', OLD.organization_id USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NULL;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER membership_keep_one_owner AFTER UPDATE OR DELETE ON membership FOR EACH ROW EXECUTE FUNCTION membership_keep_one_owner()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS membership_keep_one_owner ON membership');
        $this->addSql('DROP FUNCTION IF EXISTS membership_keep_one_owner()');
        $this->addSql('DROP TRIGGER IF EXISTS audit_log_no_truncate ON audit_log');
        $this->addSql('DROP TRIGGER IF EXISTS audit_log_no_update_delete ON audit_log');
        $this->addSql('DROP FUNCTION IF EXISTS audit_log_prevent_mutation()');
        $this->addSql('ALTER TABLE reset_password_request DROP CONSTRAINT FK_7CE748AA76ED395');
        $this->addSql('ALTER TABLE invitation DROP CONSTRAINT FK_F11D61A232C8A3DE');
        $this->addSql('ALTER TABLE invitation DROP CONSTRAINT FK_F11D61A2A7B4A7E3');
        $this->addSql('ALTER TABLE membership DROP CONSTRAINT FK_86FFD285A76ED395');
        $this->addSql('ALTER TABLE membership DROP CONSTRAINT FK_86FFD28532C8A3DE');
        $this->addSql('DROP TABLE reset_password_request');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE audit_log');
        $this->addSql('DROP TABLE invitation');
        $this->addSql('DROP TABLE membership');
        $this->addSql('DROP TABLE organization');
    }
}
