<?php

declare(strict_types=1);

namespace App\Admin\Shell\Ui;

use App\Identity\Domain\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base des controleurs du back-office (L3-e). Regles :
 *  - chaque action (ou la classe) declare sa permission avec #[RequiresPermission(Permission::...)] ; sans declaration
 *    AdminPermissionGuard refuse la route (403) : jamais d'acces par defaut ;
 *  - routes sous `/{_locale}/admin` (nom `admin_*`), le 2e facteur est impose avant le controleur (AdminMfaGuard) ;
 *  - toute action qui modifie l'etat est un POST protege par un jeton CSRF PROPRE a l'action (et a l'objet) ;
 *  - aucun texte en dur ni style/script en ligne dans les gabarits ; les valeurs affichees sont echappees par Twig.
 */
abstract class AdminController extends AbstractController
{
    public const LOCALES = 'fr|ar|en';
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
     * @param array<string, mixed> $context
     */
    protected function renderAdmin(string $template, array $context = [], int $status = Response::HTTP_OK): Response
    {
        return $this->render($template, $context, new Response('', $status));
    }
}
