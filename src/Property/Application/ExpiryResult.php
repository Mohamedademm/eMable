<?php

declare(strict_types=1);

namespace App\Property\Application;

/**
 * Bilan d'un passage de la tache d'expiration.
 *
 * - expired     : annonces passees en "expiree" ;
 * - skipped     : annonces ignorees (perdant d'une concurrence, transition devenue interdite) : elles seront revues au prochain passage ;
 * - interrupted : le lot s'est arrete avant la fin parce que l'EntityManager a ete ferme par un echec de flush.
 */
final readonly class ExpiryResult
{
    public function __construct(
        public int $expired,
        public int $skipped,
        public bool $interrupted,
    ) {
    }
}
