<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Console;

use App\Notification\Application\EmailRequeuer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Relance les e-mails de notification non partis (a lancer periodiquement : cron / planificateur). Ne montre ni adresse ni motif.
 */
#[AsCommand(name: 'app:notifications:requeue-emails', description: 'Requeue notification e-mails that were never sent (queue outage, lost message).')]
final class RequeueEmailsCommand extends Command
{
    public function __construct(private readonly EmailRequeuer $requeuer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Only e-mails created or queued at least N minutes ago.', (string) EmailRequeuer::DEFAULT_OLDER_THAN_MINUTES)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of e-mails per run.', (string) EmailRequeuer::DEFAULT_LIMIT)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be requeued.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $olderThan = filter_var($input->getOption('older-than'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 525_600]]);
        $limit = filter_var($input->getOption('limit'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5_000]]);
        if (false === $olderThan || false === $limit) {
            $io->error('--older-than must be 0..525600 (minutes) and --limit 1..5000.');

            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $result = $this->requeuer->requeue($olderThan, $limit, $dryRun);
        $io->success(\sprintf('%d e-mail(s) due, %d requeued%s.', $result['found'], $result['queued'], $dryRun ? ' (dry run)' : ''));

        return !$dryRun && $result['queued'] < $result['found'] ? Command::FAILURE : Command::SUCCESS;
    }
}
