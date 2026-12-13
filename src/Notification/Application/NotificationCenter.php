<?php

declare(strict_types=1);

namespace App\Notification\Application;

use App\Identity\Domain\User;
use App\Notification\Domain\Notification;
use App\Notification\Infrastructure\Doctrine\NotificationRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Notifications in-app d'UN utilisateur (L3-d) : liste paginee, pastille, marquer lu.
 * Toutes les operations recoivent l'utilisateur courant et ne voient QUE ses lignes (jamais de lecture par identifiant seul).
 */
final class NotificationCenter
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{items: list<Notification>, total: int, unread: int, page: int, pages: int}
     */
    public function page(User $user, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $total = $this->notifications->countOfUser($user);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));

        return [
            'items' => $this->notifications->findPageOfUser($user, $page, $perPage),
            'total' => $total,
            'unread' => $this->notifications->countOfUser($user, unreadOnly: true),
            'page' => $page,
            'pages' => $pages,
        ];
    }

    public function unreadCount(User $user): int
    {
        return $this->notifications->countOfUser($user, unreadOnly: true);
    }

    /**
     * @return bool false : la notification n'existe pas OU appartient a quelqu'un d'autre (les deux cas sont indiscernables)
     */
    public function markRead(User $user, Uuid $id): bool
    {
        if (null === $this->notifications->findOneOfUser($id, $user)) {
            return false;
        }
        $this->notifications->markReadForUser($id, $user, $this->clock->now());

        return true;
    }

    public function markAllRead(User $user): int
    {
        return $this->notifications->markAllReadForUser($user, $this->clock->now());
    }
}
