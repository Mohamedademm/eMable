<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * `X-Robots-Tag: noindex, nofollow` COTE SERVEUR sur les zones privees et les points d'acces techniques (L4-m). robots.txt n'EMPECHE PAS
 * l'indexation d'une URL referencee ailleurs (il interdit seulement de l'explorer) : l'en-tete, lui, est lu par le robot qui obtient la reponse,
 * y compris pour une redirection (ex. /fr/admin -> connexion) et pour une reponse JSON ou sans HTML.
 *
 * Aussi : `noindex` sur les reponses 404, 410 et 429 (une page d'erreur n'a rien a faire dans un index ; la meme valeur pour une reference
 * inconnue et pour une annonce non publiee, donc aucune difference observable entre elles).
 * Un en-tete deja pose par un controleur (ex. `noindex` de map.json) est conserve tel quel.
 */
final class RobotsTagSubscriber implements EventSubscriberInterface
{
    public const HEADER = 'X-Robots-Tag';
    public const PRIVATE_VALUE = 'noindex, nofollow';
    public const ERROR_VALUE = 'noindex';

    /** Segments (apres /fr, /ar ou /en) des zones privees ou techniques. */
    private const PRIVATE_SEGMENTS = [
        'admin', 'account', 'my-listings', 'login', 'register', 'verify', 'reset-password', '2fa', '2fa_check',
        'organization', 'organizations', 'invitations', 'styleguide', 'search',
    ];

    /** Chemins non localises. */
    private const PRIVATE_PATHS = ['/logout', '/health'];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -20]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        if ($headers->has(self::HEADER)) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();
        if (self::isPrivate($path)) {
            $headers->set(self::HEADER, self::PRIVATE_VALUE);

            return;
        }
        if (\in_array($event->getResponse()->getStatusCode(), [404, 410, 429], true)) {
            $headers->set(self::HEADER, self::ERROR_VALUE);
        }
    }

    /** Zone privee ou technique : jamais une page a indexer. */
    public static function isPrivate(string $path): bool
    {
        if (\in_array($path, self::PRIVATE_PATHS, true) || str_starts_with($path, '/_')) {
            return true;
        }
        if (1 !== preg_match('~\A/(?:fr|ar|en)/([^/]+)(/.*)?\z~D', $path, $m)) {
            return false;
        }
        if (\in_array($m[1], self::PRIVATE_SEGMENTS, true)) {
            return true;
        }

        // Catalogue : le JSON de la carte et le point de recherche par reference ne sont pas des pages.
        return 'listings' === $m[1] && 1 === preg_match('~\A/(?:map\.json|ref(?:/|\z))~D', $m[2] ?? '');
    }
}
