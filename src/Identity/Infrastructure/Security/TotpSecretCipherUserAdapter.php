<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;

/**
 * Vue d'un utilisateur dont le secret TOTP est dechiffre, transmise au vrai authentificateur de
 * scheb/2fa (qui ne sait calculer qu'avec le secret en clair). Vit le temps d'un appel.
 *
 * @internal
 */
final class TotpSecretCipherUserAdapter implements TwoFactorInterface
{
    public function __construct(
        private readonly TwoFactorInterface $user,
        private readonly TotpSecretCipher $cipher,
    ) {
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->user->isTotpAuthenticationEnabled();
    }

    public function getTotpAuthenticationUsername(): ?string
    {
        return $this->user->getTotpAuthenticationUsername();
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        $stored = $this->user->getTotpAuthenticationConfiguration();
        if (null === $stored) {
            return null;
        }

        return new TotpConfiguration($this->cipher->decrypt($stored->getSecret()), $stored->getAlgorithm(), $stored->getPeriod(), $stored->getDigits());
    }
}
