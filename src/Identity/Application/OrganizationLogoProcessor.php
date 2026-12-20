<?php

declare(strict_types=1);

namespace App\Identity\Application;

/**
 * Port : controle, re-encodage et stockage du logo d'une agence. Le module Identity ne connait pas les images : l'adaptateur (couche Web)
 * REUTILISE les controles d'envoi des photos d'annonce du Lot 2.B (type reel, dimensions, re-encodage GD sans metadonnees, stockage hors
 * de public/) au lieu de les dupliquer.
 */
interface OrganizationLogoProcessor
{
    /**
     * Taille maximale d'un fichier envoye, en octets (la meme que celle des photos d'annonce).
     *
     * @return positive-int
     */
    public function maxBytes(): int;

    /**
     * @throws \App\Shared\Domain\DomainError fichier refuse : getErrorCode() est la cle de traduction du motif
     */
    public function store(string $bytes): StoredLogo;

    /** Supprime un fichier de logo (idempotent, ne leve jamais). */
    public function discard(string $key): void;
}
