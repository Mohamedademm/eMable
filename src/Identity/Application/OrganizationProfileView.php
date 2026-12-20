<?php

declare(strict_types=1);

namespace App\Identity\Application;

/**
 * Profil PUBLIC d'une agence (L4-j) : DTO de lecture pour les pages publiques. Aucune entite Doctrine ne va dans Twig, et il ne
 * porte NI membres, NI e-mails, NI identifiant interne : seulement ce que l'agence a choisi de publier.
 */
final readonly class OrganizationProfileView
{
    public function __construct(
        public string $slug,
        public string $name,
        /** Texte brut (a echapper, puis nl2br apres echappement). */
        public ?string $description,
        public ?string $areas,
        public bool $hasLogo,
    ) {
    }
}
