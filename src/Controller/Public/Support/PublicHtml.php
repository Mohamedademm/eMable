<?php

declare(strict_types=1);

namespace App\Controller\Public\Support;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;

/**
 * En-tetes communs des pages HTML publiques (L4-o) : JAMAIS de cache partage (le nonce de la CSP change a chaque requete : une page
 * mise en cache partage serait invalide ET affaiblirait la CSP), revalidation a chaque fois dans le cache du navigateur.
 *
 * Pas d'ETag/304 : une reponse 304 porterait une CSP avec un NOUVEAU nonce alors que le navigateur rejouerait l'ancien corps (nonce
 * different) ; les scripts de la page seraient alors bloques. A reetudier avec une CSP a hachages (note du plan, Lot 6).
 */
final class PublicHtml
{
    private function __construct()
    {
    }

    public static function privateNoCache(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-cache');
        // Symfony remplacerait Cache-Control des qu'une session est lue ; ces pages n'ont aucune donnee propre a l'utilisateur.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
