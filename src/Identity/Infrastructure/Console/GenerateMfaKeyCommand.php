<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Infrastructure\Security\TotpSecretCipher;
use App\Identity\Infrastructure\Security\TotpSecretCipherException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Genere une cle MFA_ENCRYPTION_KEY ("<id>:<base64>") sur la sortie standard, seule ligne ecrite
 * (a rediriger vers .env.local ou vers `secrets:set`). Rien n'est stocke par la commande.
 */
#[AsCommand(name: 'app:mfa:generate-key', description: 'Print a new MFA_ENCRYPTION_KEY value (id:base64). Never commit it.')]
final class GenerateMfaKeyCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('id', null, InputOption::VALUE_REQUIRED, 'Key identifier ([A-Za-z0-9_-], 16 characters at most)', 'k'.date('Ym'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $output->writeln(TotpSecretCipher::generateKeyDefinition((string) $input->getOption('id')));
        } catch (TotpSecretCipherException) {
            $output->writeln('<error>Invalid key identifier.</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
