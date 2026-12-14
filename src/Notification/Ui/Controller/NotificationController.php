<?php

declare(strict_types=1);

namespace App\Notification\Ui\Controller;

use App\Identity\Domain\User;
use App\Notification\Application\NotificationCenter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Notifications du compte (L3-d) : liste, marquer lu (une / toutes). Uniquement celles de l'utilisateur connecte :
 * l'identifiant d'une notification d'autrui est traite comme une notification inconnue (404).
 * Pages privees (jamais en cache partage, jamais indexees) ; chaque ecriture est un POST avec jeton CSRF propre a l'action.
 */
#[Route('/{_locale}/account/notifications', requirements: ['_locale' => 'fr|ar|en'])]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class NotificationController extends AbstractController
{
    public const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    public const CSRF_READ_ALL = 'notification_read_all';

    public function __construct(private readonly NotificationCenter $center)
    {
    }

    public static function readTokenId(string $id): string
    {
        return 'notification_read_'.$id;
    }

    #[Route('', name: 'app_notifications', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $result = $this->center->page($this->currentUser(), $request->query->getInt('page', 1));

        $response = $this->render('notification/index.html.twig', [
            ...$result,
            'locale' => $request->getLocale(),
            'read_all_token_id' => self::CSRF_READ_ALL,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/read-all', name: 'app_notification_read_all', methods: ['POST'])]
    public function readAll(Request $request): Response
    {
        $this->assertCsrf($request, self::CSRF_READ_ALL);
        $this->center->markAllRead($this->currentUser());
        $this->addFlash('success', 'notification.flash.read_all');

        return $this->back();
    }

    #[Route('/{id}/read', name: 'app_notification_read', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function read(Request $request, string $id): Response
    {
        $this->assertCsrf($request, self::readTokenId($id));
        if (!$this->center->markRead($this->currentUser(), Uuid::fromString($id))) {
            throw $this->createNotFoundException();
        }
        // Message de statut (role="status" dans les flashes) : sans lui, un lecteur d'ecran ne sait pas que l'action a abouti.
        $this->addFlash('success', 'notification.flash.read');

        return $this->back();
    }

    private function back(): RedirectResponse
    {
        // Destination FIXE (jamais un parametre de la requete : pas de redirection ouverte).
        return $this->redirectToRoute('app_notifications');
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->isClosed()) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function assertCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
