<?php

declare(strict_types=1);

namespace App\Property\Ui\Controller;

use App\Identity\Domain\User;
use App\Shared\Domain\DomainError;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base des controleurs du parcours proprietaire (couche Ui du module Property).
 *
 * - routes prefixees par /{_locale} (fr|ar|en) ; pages privees, jamais indexees ni mises en cache partage ;
 * - aucun texte en dur : flash et erreurs = cles de traduction (domaine messages) ;
 * - toute action qui modifie (POST) porte un jeton CSRF avec etat propre a l'action et a l'annonce ;
 * - l'acces a une annonce passe UNIQUEMENT par ManagedListings (Voters), jamais par un depot.
 */
abstract class PropertyUiController extends AbstractController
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

    protected function assertCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Rattache une erreur metier (code de traduction) au champ concerne, sinon au formulaire.
     *
     * @param FormInterface<mixed> $form
     */
    protected function addDomainError(FormInterface $form, DomainError $error): void
    {
        $parameters = $error->getParameters();
        $field = $parameters['field'] ?? null;
        $target = \is_string($field) && $form->has($field) ? $form->get($field) : $form;
        $target->addError(new FormError($error->getErrorCode(), $error->getErrorCode(), $parameters));
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function privatePage(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        $response = $this->render($template, $context, new Response('', $status));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
