<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * robots.txt dynamique (L4-l). Interdit l'EXPLORATION des zones privees, des points techniques (JSON de carte, recherche par reference,
 * suggestion) et des parametres qui ne produisent jamais une page a indexer (recherche texte, tri, vue, rectangle, pagination fine). Il
 * ne REMPLACE PAS le `noindex` : l'en-tete X-Robots-Tag (RobotsTagSubscriber) et la balise robots l'assurent, car robots.txt n'empeche pas
 * l'indexation d'une URL referencee ailleurs.
 *
 * Ne bloque PAS les ressources de rendu (/assets, /media) : un robot doit pouvoir afficher la page. Le sitemap est donne en URL ABSOLUE
 * sur l'hote de confiance (SeoHost), jamais d'apres l'en-tete Host.
 *
 * Compromis assume : une URL bloquee ici (ex. `?sort=`) ne peut plus montrer sa balise `noindex` au robot ; ces URL ne sont ni dans le sitemap
 * ni indexables, et leur canonique pointe vers la base propre.
 */
#[AsController]
final class RobotsController
{
    /** Zones privees, par langue. */
    private const PRIVATE_SEGMENTS = ['admin', 'account', 'my-listings', 'login', 'register', 'verify', 'reset-password', '2fa', 'organization', 'invitations', 'styleguide'];

    /** Parametres de requete sans page indexable derriere. */
    private const BLOCKED_PARAMETERS = ['q', 'ref', 'sort', 'view', 'bbox', 'per_page'];

    public function __construct(private readonly SeoHost $host)
    {
    }

    #[Route('/robots.txt', name: 'seo_robots', methods: ['GET'])]
    public function __invoke(): Response
    {
        $lines = ['User-agent: *'];
        foreach (SeoHeadBuilder::LOCALES as $locale) {
            foreach (self::PRIVATE_SEGMENTS as $segment) {
                $lines[] = 'Disallow: /'.$locale.'/'.$segment;
            }
            $lines[] = 'Disallow: /'.$locale.'/listings/map.json';
            $lines[] = 'Disallow: /'.$locale.'/listings/ref/';
            $lines[] = 'Disallow: /'.$locale.'/search/';
        }
        $lines[] = 'Disallow: /logout';
        foreach (self::BLOCKED_PARAMETERS as $parameter) {
            $lines[] = 'Disallow: /*?'.$parameter.'=';
            $lines[] = 'Disallow: /*&'.$parameter.'=';
        }
        $lines[] = '';
        $lines[] = 'Sitemap: '.$this->host->absolute('/sitemap.xml');

        $response = new Response(implode("\n", $lines)."\n", Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->headers->set('Cache-Control', 'public, max-age=3600');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
