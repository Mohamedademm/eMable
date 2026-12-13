<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Twig;

use App\Identity\Domain\User;
use App\Notification\Application\NotificationCenter;
use App\Notification\Ui\Controller\NotificationController;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonctions Twig des notifications : pastille (nombre de non lues de l'utilisateur CONNECTE, 0 si anonyme)
 * et identifiant du jeton CSRF de "marquer lu". Aucun etat conserve entre deux requetes.
 */
final class NotificationExtension extends AbstractExtension
{
    public function __construct(
        private readonly NotificationCenter $center,
        private readonly Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('notification_unread_count', $this->unreadCount(...)),
            new TwigFunction('notification_read_token_id', NotificationController::readTokenId(...)),
        ];
    }

    public function unreadCount(): int
    {
        $user = $this->security->getUser();

        return $user instanceof User && !$user->isClosed() ? $this->center->unreadCount($user) : 0;
    }
}
