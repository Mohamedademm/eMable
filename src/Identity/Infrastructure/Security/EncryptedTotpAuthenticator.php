<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Decore l'authentificateur TOTP de scheb/2fa (L3-l) : l'utilisateur porte le secret CHIFFRE ; ici il est
 * dechiffre juste avant le calcul. Tous les usages (fournisseur 2FA, contrainte de validation, MfaController)
 * passent par ce decorateur. Sans cle valide ou devant un secret en clair : exception, le code est refuse
 * (echec ferme).
 */
#[AsDecorator(decorates: 'scheb_two_factor.security.totp_authenticator')]
final class EncryptedTotpAuthenticator implements TotpAuthenticatorInterface
{
    public function __construct(
        #[AutowireDecorated]
        private readonly TotpAuthenticatorInterface $inner,
        private readonly TotpSecretCipher $cipher,
    ) {
    }

    public function checkCode(TwoFactorInterface $user, string $code): bool
    {
        return $this->inner->checkCode(new TotpSecretCipherUserAdapter($user, $this->cipher), $code);
    }

    public function getQRContent(TwoFactorInterface $user): string
    {
        return $this->inner->getQRContent(new TotpSecretCipherUserAdapter($user, $this->cipher));
    }

    /** Secret EN CLAIR : l'appelant doit le passer a TotpSecretCipher::encrypt() avant de le stocker. */
    public function generateSecret(): string
    {
        return $this->inner->generateSecret();
    }
}
