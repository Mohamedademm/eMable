<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Property\Domain\Event\ListingDecided;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Vide les listes de filtres (villes/regions ayant des annonces publiees) APRES la validation d'une decision de moderation
 * (ListingDecided::COMMITTED) : jamais dans la transaction (un retour arriere ne doit rien avoir vide). Le TTL de 60 s borne de toute facon
 * l'ecart pour les autres transitions (vente, archivage, expiration), qui n'emettent pas cet evenement.
 */
final class SearchCacheInvalidator
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    #[AsEventListener(event: ListingDecided::COMMITTED)]
    public function onListingDecided(ListingDecided $event): void
    {
        foreach (['fr', 'ar', 'en'] as $locale) {
            $this->cache->delete(DbalListingSearch::OPTIONS_CACHE_KEY.$locale);
        }
    }
}
