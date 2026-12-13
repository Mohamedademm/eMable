<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3.B (L3-d) : notifications in-app (table notification). Aucune donnee existante : rien a migrer.
 * Plage de migrations reservee a la tache 3.B : 3200-3299.
 */
final class Version32001213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 3.B : table notification (notifications in-app des decisions de moderation)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification (id UUID NOT NULL, user_id UUID NOT NULL, type VARCHAR(50) NOT NULL, object_type VARCHAR(30) NOT NULL, object_id VARCHAR(36) NOT NULL, payload JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, read_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_notification_user_unread ON notification (user_id, read_at, created_at)');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT FK_BF5476CAA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification');
    }
}
