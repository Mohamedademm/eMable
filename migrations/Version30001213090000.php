<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3.0 (L3-l) : le secret TOTP est stocke chiffre ("v1:<cle>:<base64>"), plus long qu'un secret base32 :
 * app_user.totp_secret passe de VARCHAR(255) a VARCHAR(512). Cette migration ne chiffre RIEN (elle n'a pas la
 * cle) : les secrets existants sont chiffres par `bin/console app:mfa:encrypt-secrets`, a lancer apres le
 * deploiement (tant que ce n'est pas fait, ils sont refuses par le MFA : echec ferme).
 */
final class Version30001213090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lot 3.0 : app_user.totp_secret VARCHAR(512) (secret TOTP chiffre)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ALTER totp_secret TYPE VARCHAR(512)');
    }

    public function down(Schema $schema): void
    {
        // Echoue (volontairement) si des secrets chiffres plus longs que 255 caracteres existent : les redechiffrer d'abord (--revert).
        $this->addSql('ALTER TABLE app_user ALTER totp_secret TYPE VARCHAR(255)');
    }
}
