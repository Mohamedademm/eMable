<?php

declare(strict_types=1);

namespace App\Search\Domain;

use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Fragment d'URL lisible derive du titre A L'AFFICHAGE (pas de colonne, L4-i) : ASCII translittere, jamais de caracteres
 * arabes dans le chemin (L4-q). Vide quand le titre n'a rien d'exploitable : l'URL se reduit alors a la reference.
 * La REFERENCE fait foi : un slug absent ou obsolete mene a une redirection 301 vers l'URL canonique (tache 4.B).
 */
final class ListingSlug
{
    public const MAX_LENGTH = 60;

    private function __construct()
    {
    }

    public static function fromTitle(string $title): string
    {
        $slug = (new AsciiSlugger())->slug($title, '-')->lower()->toString();
        $slug = (string) preg_replace('/[^a-z0-9-]+/', '', $slug);
        $slug = trim(substr($slug, 0, self::MAX_LENGTH), '-');

        return $slug;
    }

    /** Cle d'URL de la fiche : "EM-2026-000001" ou "EM-2026-000001-bel-appartement". */
    public static function urlKey(string $reference, string $title): string
    {
        $slug = self::fromTitle($title);

        return '' === $slug ? $reference : $reference.'-'.$slug;
    }
}
