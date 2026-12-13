<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3.B (L3-d) : suivi persistant de l'e-mail d'une notification (a envoyer / mis en file / envoye), pour que la
 * commande app:notifications:requeue-emails relance un e-mail perdu (file indisponible au moment de la decision,
 * message jamais traite). Les lignes existantes (notifications deja creees) n'ont AUCUN e-mail du : email_requested = false.
 * Plage de migrations reservee a la tache 3.B : 3200-3299.
 */
final class Version32001213100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 3.B : notification.email_requested / email_queued_at / email_sent_at (relance des e-mails perdus)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification ADD email_requested BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE notification ADD email_queued_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE notification ADD email_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_notification_email_pending ON notification (email_requested, email_sent_at, email_queued_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_notification_email_pending');
        $this->addSql('ALTER TABLE notification DROP email_requested');
        $this->addSql('ALTER TABLE notification DROP email_queued_at');
        $this->addSql('ALTER TABLE notification DROP email_sent_at');
    }
}
