<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Identity\Infrastructure\Security\TotpSecretCipherException;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Migre les secrets TOTP (L3-l) : chiffre les secrets encore en clair, rechiffre ceux d'une ancienne cle
 * avec la cle courante (rotation). Idempotente (relancable : rien a faire = 0 modification), une
 * transaction par ligne protegee par un verrou optimiste (WHERE totp_secret = ancienne valeur).
 * Les valeurs ne sont JAMAIS affichees. --revert redechiffre en clair : refuse en production
 * (reversible tant qu'aucune prod, L3-l). Une valeur illisible n'est jamais modifiee et fait echouer la commande.
 */
#[AsCommand(name: 'app:mfa:encrypt-secrets', description: 'Encrypt plaintext TOTP secrets and re-encrypt them with the current key (idempotent).')]
final class EncryptTotpSecretsCommand extends Command
{
    private const PLAINTEXT_PATTERN = '/^[A-Z2-7]{16,}$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly TotpSecretCipher $cipher,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would change, modify nothing')
            ->addOption('revert', null, InputOption::VALUE_NONE, 'Decrypt back to plaintext (refused in production)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $revert = (bool) $input->getOption('revert');

        if ($revert && 'prod' === $this->environment) {
            $io->error('--revert is refused in production.');

            return Command::FAILURE;
        }
        try {
            $this->cipher->assertReady();
        } catch (TotpSecretCipherException $e) {
            $io->error('MFA_ENCRYPTION_KEY is missing or invalid ('.$e->getReason().').');

            return Command::FAILURE;
        }

        $counts = ['encrypted' => 0, 'rotated' => 0, 'decrypted' => 0, 'unchanged' => 0, 'failed' => 0];
        /** @var list<array{id: string, totp_secret: string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT id, totp_secret FROM app_user WHERE totp_secret IS NOT NULL ORDER BY id');
        foreach ($rows as $row) {
            $stored = $row['totp_secret'];
            try {
                [$target, $kind] = $this->plan($stored, $revert);
            } catch (TotpSecretCipherException $e) {
                ++$counts['failed'];
                $io->warning(\sprintf('User %s left untouched (%s).', $row['id'], $e->getReason()));
                continue;
            }
            if (null === $target) {
                ++$counts['unchanged'];
                continue;
            }
            if (!$dryRun && !$this->replace($row['id'], $stored, $target)) {
                ++$counts['failed'];
                $io->warning(\sprintf('User %s changed concurrently, left untouched (re-run).', $row['id']));
                continue;
            }
            ++$counts[$kind];
        }

        $io->success(\sprintf(
            '%sencrypted: %d, rotated: %d, decrypted: %d, unchanged: %d, failed: %d.',
            $dryRun ? '[dry-run] ' : '',
            $counts['encrypted'],
            $counts['rotated'],
            $counts['decrypted'],
            $counts['unchanged'],
            $counts['failed'],
        ));

        return $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @return array{string|null, string} [nouvelle valeur ou null si rien a faire, nature du changement]
     */
    private function plan(string $stored, bool $revert): array
    {
        if ($this->cipher->isEncrypted($stored)) {
            if ($revert) {
                return [$this->cipher->decrypt($stored), 'decrypted'];
            }

            // Verification par DECHIFFREMENT reel (jamais un simple controle de forme) : une valeur alteree, meme sous la
            // cle courante, leve ici et n'est pas modifiee.
            $plain = $this->cipher->decrypt($stored);

            return $this->cipher->isEncryptedWithCurrentKey($stored) ? [null, 'unchanged'] : [$this->cipher->encrypt($plain), 'rotated'];
        }
        if (1 !== preg_match(self::PLAINTEXT_PATTERN, $stored)) {
            // Ni chiffre ni secret base32 plausible : on ne touche a rien.
            throw TotpSecretCipherException::because(TotpSecretCipherException::MALFORMED);
        }

        return $revert ? [null, 'unchanged'] : [$this->cipher->encrypt($stored), 'encrypted'];
    }

    private function replace(string $id, string $old, string $new): bool
    {
        return $this->connection->transactional(
            fn (): bool => 1 === $this->connection->executeStatement(
                'UPDATE app_user SET totp_secret = :new WHERE id = :id AND totp_secret = :old',
                ['new' => $new, 'id' => $id, 'old' => $old],
            ),
        );
    }
}
