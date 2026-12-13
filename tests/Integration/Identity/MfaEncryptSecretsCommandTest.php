<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Infrastructure\Console\EncryptTotpSecretsCommand;
use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Migration des secrets TOTP existants (L3-l). Cles generees a la volee, base de test (transaction annulee).
 */
final class MfaEncryptSecretsCommandTest extends DatabaseTestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testEncryptsPlaintextSecretsIsIdempotentAndNeverPrintsThem(): void
    {
        $user = $this->legacyUser('mfa.mig.a', self::SECRET);
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));

        $tester = $this->runCommand($cipher);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('encrypted: 1', $tester->getDisplay());
        self::assertStringNotContainsString(self::SECRET, $tester->getDisplay());
        $stored = $this->stored($user);
        self::assertStringStartsWith('v1:k1:', $stored);
        self::assertSame(self::SECRET, $cipher->decrypt($stored));

        // 2e passage : rien a faire, valeur strictement inchangee (pas de rechiffrement inutile).
        $again = $this->runCommand($cipher);
        $again->assertCommandIsSuccessful();
        self::assertStringContainsString('encrypted: 0', $again->getDisplay());
        self::assertStringContainsString('unchanged: 1', $again->getDisplay());
        self::assertSame($stored, $this->stored($user));
    }

    public function testRotationReEncryptsWithTheCurrentKey(): void
    {
        $old = TotpSecretCipher::generateKeyDefinition('old1');
        $new = TotpSecretCipher::generateKeyDefinition('new1');
        $user = $this->legacyUser('mfa.mig.b', (new TotpSecretCipher($old))->encrypt(self::SECRET));

        $tester = $this->runCommand(new TotpSecretCipher($new, $old));

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('rotated: 1', $tester->getDisplay());
        self::assertStringStartsWith('v1:new1:', $this->stored($user));
        self::assertSame(self::SECRET, (new TotpSecretCipher($new))->decrypt($this->stored($user)));
    }

    public function testDryRunChangesNothing(): void
    {
        $user = $this->legacyUser('mfa.mig.c', self::SECRET);

        $tester = $this->runCommand(new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1')), ['--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('[dry-run] encrypted: 1', $tester->getDisplay());
        self::assertSame(self::SECRET, $this->stored($user));
    }

    public function testRevertGoesBackToPlaintextOutsideProductionOnly(): void
    {
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));
        $user = $this->legacyUser('mfa.mig.d', $cipher->encrypt(self::SECRET));

        $prod = $this->runCommand($cipher, ['--revert' => true], 'prod');
        self::assertSame(1, $prod->getStatusCode());
        self::assertStringStartsWith('v1:k1:', $this->stored($user), 'Refuse en production : rien modifie.');

        $this->runCommand($cipher, ['--revert' => true])->assertCommandIsSuccessful();
        self::assertSame(self::SECRET, $this->stored($user));
    }

    public function testWithoutAKeyOrWithAnUnreadableValueItFailsAndTouchesNothing(): void
    {
        $user = $this->legacyUser('mfa.mig.e', self::SECRET);
        $garbage = $this->legacyUser('mfa.mig.f', 'not-a-secret!');

        $noKey = $this->runCommand(new TotpSecretCipher(''));
        self::assertSame(1, $noKey->getStatusCode());
        self::assertStringNotContainsString(self::SECRET, $noKey->getDisplay());
        self::assertSame(self::SECRET, $this->stored($user));

        $tester = $this->runCommand(new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1')));
        self::assertSame(1, $tester->getStatusCode(), 'Une valeur illisible fait echouer la commande.');
        self::assertSame('not-a-secret!', $this->stored($garbage), 'Valeur illisible jamais modifiee.');
        self::assertStringStartsWith('v1:k1:', $this->stored($user), 'Les autres lignes sont quand meme traitees.');
        self::assertStringNotContainsString('not-a-secret', $tester->getDisplay());
    }

    public function testAnAlteredValueUnderTheCurrentKeyIsDetectedByRealDecryption(): void
    {
        $cipher = new TotpSecretCipher(TotpSecretCipher::generateKeyDefinition('k1'));
        $good = $this->legacyUser('mfa.mig.g', $cipher->encrypt(self::SECRET));
        $altered = $cipher->encrypt(self::SECRET);
        // Meme format, meme identifiant de cle, charge utile alteree (un octet de la boite).
        [$prefix, $payload] = [substr($altered, 0, 6), (string) base64_decode(substr($altered, 6), true)];
        $payload[\strlen($payload) - 1] = \chr(\ord($payload[\strlen($payload) - 1]) ^ 1);
        $altered = $prefix.base64_encode($payload);
        self::assertTrue($cipher->isEncryptedWithCurrentKey($altered), 'precondition : un controle de forme seul le croirait valide');
        $bad = $this->legacyUser('mfa.mig.h', $altered);

        foreach ([[], ['--dry-run' => true]] as $options) {
            $tester = $this->runCommand($cipher, $options);
            self::assertSame(1, $tester->getStatusCode(), 'Une valeur alteree fait echouer la commande.');
            self::assertStringContainsString('failed: 1', $tester->getDisplay());
            self::assertStringContainsString('unchanged: 1', $tester->getDisplay(), 'la valeur saine est verifiee et inchangee');
            self::assertSame($altered, $this->stored($bad), 'Valeur alteree jamais modifiee.');
        }
        self::assertSame(self::SECRET, $cipher->decrypt($this->stored($good)));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(TotpSecretCipher $cipher, array $options = [], string $environment = 'test'): CommandTester
    {
        $tester = new CommandTester(new EncryptTotpSecretsCommand($this->connection, $cipher, $environment));
        $tester->execute($options);

        return $tester;
    }

    private function legacyUser(string $local, string $totpSecret): string
    {
        $user = $this->newUser($local);
        $this->em->flush();
        $id = $user->getId()->toRfc4122();
        $this->connection->executeStatement('UPDATE app_user SET totp_secret = :s, totp_enabled_at = now() WHERE id = :id', ['s' => $totpSecret, 'id' => $id]);

        return $id;
    }

    private function stored(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT totp_secret FROM app_user WHERE id = :id', ['id' => $id]);
    }
}
