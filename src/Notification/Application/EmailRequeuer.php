<?php

declare(strict_types=1);

namespace App\Notification\Application;

use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Relance des e-mails de notification non partis (L3-d) : file indisponible au moment de la decision, message perdu ou
 * reste dans la file d'echecs. Sans risque de doublon : le handler n'envoie pas deux fois (email_sent_at).
 * Une ligne mise en file (ou creee) depuis moins de $olderThanMinutes est laissee tranquille (le worker est peut-etre
 * simplement en cours).
 */
final class EmailRequeuer
{
    public const DEFAULT_OLDER_THAN_MINUTES = 15;
    public const DEFAULT_LIMIT = 200;

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{found: int, queued: int} dus ; effectivement remis en file (0 en simulation)
     */
    public function requeue(int $olderThanMinutes = self::DEFAULT_OLDER_THAN_MINUTES, int $limit = self::DEFAULT_LIMIT, bool $dryRun = false): array
    {
        $now = $this->clock->now();
        $due = $this->notifications->findEmailsToRequeue($now->modify(\sprintf('-%d minutes', max(0, $olderThanMinutes))), $limit);

        $queued = 0;
        foreach ($due as $notification) {
            if ($dryRun) {
                continue;
            }
            try {
                $this->bus->dispatch(new SendDecisionEmail($notification->getId()->toRfc4122()));
                $this->notifications->markEmailQueued($notification->getId(), $now);
                ++$queued;
            } catch (\Throwable $e) {
                // File toujours indisponible : inutile d'insister sur le reste, la prochaine execution reprendra.
                $this->logger->error('Decision e-mails could not be requeued; will retry on the next run.', ['exception' => $e::class]);
                break;
            }
        }

        return ['found' => \count($due), 'queued' => $queued];
    }
}
