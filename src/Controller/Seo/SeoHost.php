<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hote CANONIQUE de confiance (L4-l) : seule source des URL absolues du SEO. Il vient de la configuration (`app.canonical_host`), jamais de
 * l'en-tete `Host` ni de `X-Forwarded-*` de la requete, qu'un client peut falsifier (empoisonnement de cache, canonique pointant ailleurs).
 * Une valeur invalide (chemin, requete, identifiants, schema inconnu) leve une exception au demarrage : echec ferme.
 */
final class SeoHost
{
    private readonly string $origin;

    public function __construct(#[Autowire('%app.canonical_host%')] string $configured)
    {
        $origin = rtrim(trim($configured), '/');
        if (1 !== preg_match('~\Ahttps?://[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?(:\d{1,5})?\z~Di', $origin)) {
            throw new \LogicException('app.canonical_host must be a scheme and host only (e.g. https://www.example.tn), with no path, query or credentials.');
        }
        $this->origin = $origin;
    }

    public function origin(): string
    {
        return $this->origin;
    }

    /**
     * @param string $path chemin absolu produit par le routeur ("/fr/listings/EM-2026-000001"), eventuellement suivi d'une requete
     */
    public function absolute(string $path): string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new \InvalidArgumentException('An absolute path is required.');
        }

        return $this->origin.$path;
    }
}
