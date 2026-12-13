<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Identity\Infrastructure\Security\TotpSecretCipherException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Chiffrement du secret TOTP (L3-l). Cles generees a la volee (aucune cle reelle dans le depot).
 */
final class TotpSecretCipherTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testRoundTripNeverStoresThePlaintextAndUsesAFreshNonce(): void
    {
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));

        $a = $cipher->encrypt(self::SECRET);
        $b = $cipher->encrypt(self::SECRET);

        self::assertStringStartsWith('v1:k1:', $a);
        self::assertStringNotContainsString(self::SECRET, $a);
        self::assertNotSame($a, $b, 'Nonce aleatoire : deux chiffrements du meme secret different.');
        self::assertSame(self::SECRET, $cipher->decrypt($a));
        self::assertSame(self::SECRET, $cipher->decrypt($b));
    }

    public function testRotationDecryptsWithThePreviousKeyAndReEncryptsWithTheCurrentOne(): void
    {
        $old = TotpSecretCipher::generateKeyDefinition('old1');
        $new = TotpSecretCipher::generateKeyDefinition('new1');
        $stored = (new TotpSecretCipher($old))->encrypt(self::SECRET);

        $rotating = new TotpSecretCipher($new, $old);
        self::assertSame(self::SECRET, $rotating->decrypt($stored), 'Ancienne cle encore acceptee en lecture.');
        self::assertFalse($rotating->isEncryptedWithCurrentKey($stored));

        $rotated = $rotating->rotate($stored);
        self::assertStringStartsWith('v1:new1:', $rotated);
        self::assertTrue($rotating->isEncryptedWithCurrentKey($rotated));
        // Une fois l'ancienne cle retiree, le rechiffre se lit toujours, l'ancien non.
        $after = new TotpSecretCipher($new);
        self::assertSame(self::SECRET, $after->decrypt($rotated));
        $this->expectFailure(TotpSecretCipherException::UNKNOWN_KEY, static fn () => $after->decrypt($stored));
    }

    #[DataProvider('unusableKeys')]
    public function testWithoutAValidKeyEverythingFailsClosed(string $current, string $previous, string $reason): void
    {
        $cipher = new TotpSecretCipher($current, $previous);

        $this->expectFailure($reason, static fn () => $cipher->encrypt(self::SECRET));
        $this->expectFailure($reason, static fn () => $cipher->decrypt('v1:k1:'.base64_encode(str_repeat('a', 60))));
        $this->expectFailure($reason, static fn () => $cipher->assertReady());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unusableKeys(): iterable
    {
        $good = TotpSecretCipher::generateKeyDefinition('k1');
        yield 'cle absente' => ['', '', TotpSecretCipherException::NOT_CONFIGURED];
        yield 'cle blanche' => ['   ', '', TotpSecretCipherException::NOT_CONFIGURED];
        yield 'sans identifiant' => [base64_encode(random_bytes(32)), '', TotpSecretCipherException::INVALID_KEY];
        yield 'mauvaise taille' => ['k1:'.base64_encode('trop-courte'), '', TotpSecretCipherException::INVALID_KEY];
        yield 'base64 invalide' => ['k1:***', '', TotpSecretCipherException::INVALID_KEY];
        yield 'identifiant invalide' => ['k 1:'.base64_encode(random_bytes(32)), '', TotpSecretCipherException::INVALID_KEY];
        yield 'ancienne cle invalide' => [$good, 'k0:xyz', TotpSecretCipherException::INVALID_KEY];
        yield 'identifiant en double' => [$good, $good, TotpSecretCipherException::INVALID_KEY];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableValues(): iterable
    {
        yield 'secret en clair' => [self::SECRET];
        yield 'vide' => [''];
        yield 'prefixe seul' => ['v1:'];
        yield 'sans charge utile' => ['v1:k1:'];
        yield 'mauvaise version' => ['v2:k1:AAAA'];
        yield 'base64 invalide' => ['v1:k1:***'];
        yield 'trop court' => ['v1:k1:QUJD'];
    }

    #[DataProvider('unreadableValues')]
    public function testPlaintextAndMalformedValuesAreRefused(string $stored): void
    {
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));

        $this->expectFailure(TotpSecretCipherException::MALFORMED, static fn () => $cipher->decrypt($stored));
    }

    public function testATamperedOrForeignCiphertextIsRefused(): void
    {
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));
        $stored = $cipher->encrypt(self::SECRET);
        $raw = (string) base64_decode(explode(':', $stored, 3)[2], true);
        $raw[\strlen($raw) - 1] = $raw[\strlen($raw) - 1] ^ "\x01";
        $tampered = 'v1:k1:'.base64_encode($raw);
        // Meme identifiant, autre cle : lisible comme "k1" mais non dechiffrable.
        $other = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));

        $this->expectFailure(TotpSecretCipherException::DECRYPTION_FAILED, static fn () => $cipher->decrypt($tampered));
        $this->expectFailure(TotpSecretCipherException::DECRYPTION_FAILED, static fn () => $other->decrypt($stored));
    }

    public function testErrorMessagesNeverContainKeysSecretsOrCiphertext(): void
    {
        $key = TotpSecretCipher::generateKeyDefinition('k1');
        $cipher = new TotpSecretCipher($key);
        $stored = $cipher->encrypt(self::SECRET);
        $payload = explode(':', $stored, 3)[2];
        $keyMaterial = explode(':', $key, 2)[1];
        $other = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));

        // Environnement de developpement (arguments conserves dans les traces) : #[\SensitiveParameter] doit les masquer.
        $previousIni = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([
                static fn () => $other->decrypt($stored),
                static fn () => $cipher->decrypt(self::SECRET),
                static fn () => (new TotpSecretCipher('k1:'.$keyMaterial.'x'))->encrypt(self::SECRET),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('Exception attendue.');
                } catch (TotpSecretCipherException $e) {
                    $text = $e->getMessage().$e->getReason().$this->stringArguments($e); // getTraceAsString tronque a 15 caracteres : on lit les arguments bruts
                    self::assertStringNotContainsString($keyMaterial, $text);
                    self::assertStringNotContainsString($payload, $text);
                    self::assertStringNotContainsString(self::SECRET, $text);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', false === $previousIni ? '1' : $previousIni);
        }
    }

    public function testKeyGenerationRejectsABadIdentifierAndProducesUsableKeys(): void
    {
        $this->expectFailure(TotpSecretCipherException::INVALID_KEY, static fn () => TotpSecretCipher::generateKeyDefinition('bad id'));
        $this->expectFailure(TotpSecretCipherException::INVALID_KEY, static fn () => TotpSecretCipher::generateKeyDefinition(str_repeat('a', 17)));
        $definition = TotpSecretCipher::generateKeyDefinition('prod-2026_12');
        (new TotpSecretCipher($definition))->assertReady();
        self::assertNotSame($definition, TotpSecretCipher::generateKeyDefinition('prod-2026_12'));
    }

    /** Arguments textuels de toutes les frames de la trace (sans les objets). */
    private function stringArguments(\Throwable $e): string
    {
        $strings = [];
        foreach ($e->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                if (\is_string($argument)) {
                    $strings[] = $argument;
                }
            }
        }

        return implode("\n", $strings);
    }

    private function expectFailure(string $reason, callable $action): void
    {
        try {
            $action();
        } catch (TotpSecretCipherException $e) {
            self::assertSame($reason, $e->getReason());

            return;
        }
        self::fail('TotpSecretCipherException attendue ('.$reason.').');
    }
}
