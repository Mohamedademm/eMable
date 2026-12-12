<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Property\Domain\Listing;

final readonly class SubmissionReport
{
    /**
     * @param list<string>  $missing    champs manquants ou invalides (cles de ListingCompleteness)
     * @param list<Listing> $duplicates annonces identiques du meme proprietaire (deja soumises ou actives)
     */
    public function __construct(
        public array $missing,
        public array $duplicates,
    ) {
    }

    public function isReady(): bool
    {
        return [] === $this->missing && [] === $this->duplicates;
    }

    /**
     * Etapes a corriger, sans doublon, pour proposer un lien par probleme.
     *
     * @return array<string, WizardStep> champ => etape
     */
    public function stepsByField(): array
    {
        $steps = [];
        foreach ($this->missing as $field) {
            $steps[$field] = WizardStep::forMissingField($field);
        }

        return $steps;
    }
}
