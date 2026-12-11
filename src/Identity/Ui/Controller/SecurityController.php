<?php

declare(strict_types=1);

namespace App\Identity\Ui\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Connexion par formulaire. La verification (POST) est faite par form_login du pare-feu
 * (CSRF "authenticate", login_throttling 5 essais / 15 min) ; ce controleur n'affiche que le formulaire.
 * Deconnexion : POST /logout (CSRF "logout"), geree par le pare-feu.
 */
#[Route('/{_locale}', requirements: ['_locale' => self::LOCALES])]
final class SecurityController extends IdentityController
{
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_account');
        }

        // L'erreur est une cle du domaine "security" (message generique : aucune enumeration de comptes).
        return $this->render('identity/security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }
}
