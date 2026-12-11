<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use App\Identity\Domain\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base des controleurs du module Identity (couche Ui).
 *
 * - Toutes les routes sont prefixees par /{_locale} (LOCALES).
 * - Aucun texte en dur : les messages flash sont des cles de traduction (domaine messages).
 * - Les formulaires a un bouton (retrait, changement de role...) portent un jeton CSRF
 *   "avec etat" (session) propre a l'action : isCsrfTokenValid(ACTION, ...).
 */
abstract class IdentityController extends AbstractController
{
    /** Langues publiques (D6), identiques a App\Controller\HomeController::LOCALES (couche Web). */
    public const LOCALES = 'fr|ar|en';

    /** Requirement d'un identifiant UUID dans une route. */
    public const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    protected function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->isClosed()) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Jeton CSRF d'un formulaire a un bouton (champ "_token").
     */
    protected function assertCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Page contenant un secret affiche une seule fois (codes de secours, cle TOTP) : jamais en cache.
     */
    protected function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
