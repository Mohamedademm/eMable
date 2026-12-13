<?php

declare(strict_types=1);

namespace App\Admin\Moderation\Ui;

use App\Property\Domain\Listing;
use App\Property\Domain\ListingCompleteness;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;

/**
 * Assemble la fiche de revue. Lecture seule : aucune ecriture, aucun controle d'acces (le controleur a deja verifie
 * permission d'acces au back-office, visibilite moderateur et droit listing.moderate sur CETTE annonce).
 */
final class ReviewSheetFactory
{
    public function __construct(
        private readonly ListingMediaRepository $media,
        private readonly ListingRepository $listings,
    ) {
    }

    public function build(Listing $listing): ReviewSheet
    {
        $media = $this->media->findOrdered($listing, true);
        $missing = ListingCompleteness::missingFields($listing, \count($media), true);
        $externalLinks = \in_array('external_links', $missing, true);

        $actions = [];
        foreach (ModerationAction::cases() as $action) {
            if (\in_array($listing->getStatus(), $action->transition()->sources(), true)) {
                $actions[] = $action;
            }
        }

        $duplicates = $this->listings->findActiveDuplicatesOf($listing);

        return new ReviewSheet(
            $listing,
            $media,
            array_values(array_filter($missing, static fn (string $field): bool => 'external_links' !== $field)),
            $externalLinks,
            $duplicates,
            $listing->getStatusHistory(),
            $actions,
        );
    }
}
