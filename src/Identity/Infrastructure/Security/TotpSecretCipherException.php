<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

/**
 * Echec du chiffrement/dechiffrement du secret TOTP (L3-l). Echec FERME : l'appelant ne doit jamais
 * retomber sur un secret en clair. Le message est une raison fixe : JAMAIS de secret, de cle ni de
 * texte chiffre dedans (les messages finissent dans les journaux et les pages d'erreur).
 */
final class TotpSecretCipherException extends \RuntimeException
{
    public const NOT_CONFIGURED = 'mfa_encryption_key_missing';
    public const INVALID_KEY = 'mfa_encryption_key_invalid';
    public const UNKNOWN_KEY = 'mfa_encryption_key_unknown';
    public const MALFORMED = 'mfa_secret_malformed';
    public const DECRYPTION_FAILED = 'mfa_secret_decryption_failed';

    private function __construct(private readonly string $reason)
    {
        parent::__construct('TOTP secret cipher failure: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
