<?php

declare(strict_types=1);

namespace App\Admin\Dashboard\Infrastructure;

use App\Admin\Dashboard\Application\DashboardKpis;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Etat partage entre l'ecouteur ORM (qui sait QU'une ecriture touche les indicateurs) et le middleware du pilote (qui sait
 * QUAND la transaction est REELLEMENT validee). Le cache n'est vide qu'a la validation : tant que la transaction englobante
 * est ouverte, une lecture concurrente ne peut ni voir les nouvelles valeurs ni remettre en cache l'etat d'avant.
 * Une annulation efface l'intention (rien n'a change). Depend du cache seul (jamais de DashboardKpis, qui depend de la
 * connexion : cycle).
 */
#[Autoconfigure(public: true)]
final class KpiInvalidationState
{
    private bool $dirty = false;

    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function markDirty(): void
    {
        $this->dirty = true;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    /** Appele APRES la validation reelle de la transaction exterieure. */
    public function committed(): void
    {
        if (!$this->dirty) {
            return;
        }
        $this->dirty = false;
        try {
            $this->cache->delete(DashboardKpis::CACHE_KEY);
        } catch (\Throwable) {
            // La transaction est validee : un cache indisponible ne la defait pas ; le TTL de 60 s borne l'ecart.
        }
    }

    /** Appele apres l'annulation de la transaction exterieure. */
    public function rolledBack(): void
    {
        $this->dirty = false;
    }
}
