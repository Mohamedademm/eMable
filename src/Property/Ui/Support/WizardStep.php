<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

/**
 * Etapes de l'assistant de creation (cahier §4.3). "Transaction" (etape 1) n'existe que pendant la creation :
 * l'operation (vente/location) est figee des la creation du brouillon. Les etapes "type" et "localisation"
 * precedent la creation du brouillon (voir NewListingController) mais restent modifiables ensuite.
 *
 * La valeur est le segment d'URL (/my-listings/{id}/edit/{step}) et la cle de traduction (wizard.step.<valeur>).
 */
enum WizardStep: string
{
    case Type = 'type';
    case Location = 'location';
    case Details = 'details';
    case Description = 'description';
    case Media = 'media';
    case Contact = 'contact';
    case Review = 'review';

    /** Motif d'URL (route) : toutes les etapes. */
    public const URL_REQUIREMENT = 'type|location|details|description|media|contact|review';

    /**
     * Etapes qui enregistrent un formulaire (les autres : photos, recapitulatif).
     */
    public function isForm(): bool
    {
        return self::Media !== $this && self::Review !== $this;
    }

    public function next(): ?self
    {
        $cases = self::cases();
        $index = array_search($this, $cases, true);

        return false === $index ? null : ($cases[$index + 1] ?? null);
    }

    /**
     * Etape qui permet de corriger un champ signale par le controle d'exhaustivite (ListingCompleteness).
     */
    public static function forMissingField(string $field): self
    {
        return match ($field) {
            'title', 'description', 'external_links' => self::Description,
            'area', 'rooms' => self::Details,
            'type' => self::Type,
            'contact' => self::Contact,
            'media' => self::Media,
            default => self::Review,
        };
    }
}
