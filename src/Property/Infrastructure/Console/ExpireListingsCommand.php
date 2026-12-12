<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Console;

use App\Property\Application\ListingTransitionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Passe en « expiree » les annonces publiees dont la fin de publication est atteinte (cahier §5.1).
 * A planifier toutes les heures (cron / planificateur du serveur) : transition SYSTEME, historisee et auditee.
 */
#[AsCommand(name: 'app:listings:expire', description: 'Expire published listings whose publication period has ended.')]
final class ExpireListingsCommand extends Command
{
    public function __construct(private readonly ListingTransitionService $transitions)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of listings expired per run.', '200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);
        if (false === $limit) {
            $output->writeln('<error>--limit must be an integer between 1 and 5000.</error>');

            return Command::INVALID;
        }

        $result = $this->transitions->expireDue($limit);
        $output->writeln(\sprintf('%d listing(s) expired.', $result->expired));
        if ($result->skipped > 0) {
            $output->writeln(\sprintf('%d listing(s) skipped (changed concurrently); they are retried on the next run.', $result->skipped));
        }
        if ($result->interrupted) {
            $output->writeln('<error>Run interrupted: the database connection state was closed by a failed update; run the command again.</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
