<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Chiffre le secret TOTP au repos (L3-l) : libsodium secretbox (XSalsa20-Poly1305), nonce aleatoire par
 * chiffrement. Cle dediee MFA_ENCRYPTION_KEY, jamais APP_SECRET.
 *
 * Formats :
 *  - cle        : "<id>:<base64 de 32 octets>", id = [A-Za-z0-9_-]{1,16} ;
 *  - anciennes  : MFA_ENCRYPTION_PREVIOUS_KEYS = liste de cles du meme format separees par des virgules
 *                 (dechiffrement seulement : rotation) ;
 *  - stockage   : "v1:<id>:<base64(nonce . boite)>" (l'id permet de choisir la cle au dechiffrement).
 *
 * Echec FERME : sans cle valide, ou devant une valeur non chiffree (ancien secret en clair), on lance
 * TotpSecretCipherException ; aucun repli en clair. Les cles ne sont lues qu'a la premiere utilisation :
 * l'application demarre sans cle, seul le MFA est refuse. Aucun message d'erreur ne contient de secret.
 *
 * Limite connue : secretbox n'a pas de donnees associees ; un acces en ecriture a la base permettrait de
 * permuter les secrets de deux comptes (hors perimetre : un tel acces ruine deja le MFA).
 */
final class TotpSecretCipher
{
    public const FORMAT = 'v1';

    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,16}$/';

    /** @var array<string, string>|null id => cle brute (32 octets) ; null tant que non chargee */
    private ?array $keys = null;
    private ?string $currentId = null;

    public function __construct(
        #[Autowire(env: 'MFA_ENCRYPTION_KEY'), \SensitiveParameter]
        private readonly string $currentKey,
        #[Autowire(env: 'MFA_ENCRYPTION_PREVIOUS_KEYS'), \SensitiveParameter]
        private readonly string $previousKeys = '',
    ) {
    }

    /**
     * Genere une definition de cle ("<id>:<base64>") a placer dans l'environnement hors depot.
     */
    public static function generateKeyDefinition(string $id): string
    {
        if (1 !== preg_match(self::ID_PATTERN, $id)) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::INVALID_KEY);
        }

        return $id.':'.base64_encode(sodium_crypto_secretbox_keygen());
    }

    /** Verifie que les cles sont presentes et valides (lance sinon). */
    public function assertReady(): void
    {
        $this->loadKeys();
    }

    public function encrypt(#[\SensitiveParameter] string $plain): string
    {
        if ('' === $plain) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::MALFORMED);
        }
        $keys = $this->loadKeys();
        $id = (string) $this->currentId;
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::FORMAT.':'.$id.':'.base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $keys[$id]));
    }

    public function decrypt(#[\SensitiveParameter] string $stored): string
    {
        $keys = $this->loadKeys();
        [$id, $payload] = $this->parse($stored);
        if (!isset($keys[$id])) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::UNKNOWN_KEY);
        }
        $raw = base64_decode($payload, true);
        if (false === $raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::MALFORMED);
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $keys[$id],
        );
        if (false === $plain) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::DECRYPTION_FAILED);
        }

        return $plain;
    }

    /** Valeur au format chiffre (sans verifier la cle) ? Sert a distinguer un ancien secret en clair. */
    public function isEncrypted(#[\SensitiveParameter] string $stored): bool
    {
        return str_starts_with($stored, self::FORMAT.':') && 3 === \count(explode(':', $stored, 3));
    }

    /** Chiffre avec la cle COURANTE (celle a laquelle la rotation doit aboutir) ? */
    public function isEncryptedWithCurrentKey(#[\SensitiveParameter] string $stored): bool
    {
        $this->loadKeys();

        return $this->isEncrypted($stored) && $this->parse($stored)[0] === $this->currentId;
    }

    /** Rechiffre une valeur avec la cle courante (rotation). */
    public function rotate(#[\SensitiveParameter] string $stored): string
    {
        return $this->encrypt($this->decrypt($stored));
    }

    /**
     * @return array<string, string>
     */
    private function loadKeys(): array
    {
        if (null !== $this->keys) {
            return $this->keys;
        }
        if ('' === trim($this->currentKey)) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::NOT_CONFIGURED);
        }
        [$currentId, $currentRaw] = $this->parseKey($this->currentKey);
        $keys = [$currentId => $currentRaw];
        $previous = array_filter(array_map('trim', explode(',', $this->previousKeys)), static fn (string $k): bool => '' !== $k);
        foreach ($previous as $definition) {
            [$id, $raw] = $this->parseKey($definition);
            if (isset($keys[$id])) {
                throw TotpSecretCipherException::because(TotpSecretCipherException::INVALID_KEY); // identifiant en double
            }
            $keys[$id] = $raw;
        }
        $this->currentId = $currentId;

        return $this->keys = $keys;
    }

    /**
     * @return array{string, string} [id, cle brute]
     */
    private function parseKey(#[\SensitiveParameter] string $definition): array
    {
        $parts = explode(':', trim($definition), 2);
        $raw = 2 === \count($parts) ? base64_decode($parts[1], true) : false;
        if (2 !== \count($parts) || 1 !== preg_match(self::ID_PATTERN, $parts[0]) || false === $raw || \SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($raw)) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::INVALID_KEY);
        }

        return [$parts[0], $raw];
    }

    /**
     * @return array{string, string} [id de cle, charge utile base64]
     */
    private function parse(#[\SensitiveParameter] string $stored): array
    {
        $parts = explode(':', $stored, 3);
        if (3 !== \count($parts) || self::FORMAT !== $parts[0] || 1 !== preg_match(self::ID_PATTERN, $parts[1]) || '' === $parts[2]) {
            throw TotpSecretCipherException::because(TotpSecretCipherException::MALFORMED);
        }

        return [$parts[1], $parts[2]];
    }
}
