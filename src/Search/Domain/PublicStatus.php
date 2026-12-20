<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Ce que le public peut savoir d'une annonce (L4-b) :
 *  - Available : fiche 200, presente dans la recherche, la carte et le sitemap ;
 *  - Reserved  : fiche 200 avec bandeau "reserve", ABSENTE de la recherche ;
 *  - Gone      : deja publiee un jour mais plus disponible (vendue, louee, expiree, archivee) : fiche 410 sans prix ni photo.
 * Tout autre etat (brouillon, soumise, moderation, correction, rejetee, suspendue, supprimee, annulee, inconnue) n'a PAS de
 * statut public : la fiche donne un 404 identique a une reference inconnue.
 */
enum PublicStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Gone = 'gone';

    /**
     * Meme regle que PublicListingPredicate (SQL), exprimee en PHP pour une seule annonce. Un test compare les deux
     * sur tous les statuts et toutes les fins de publication : elles ne peuvent pas diverger sans test rouge.
     *
     * @return self|null null = aucun statut public (404)
     */
    public static function of(string $status, ?\DateTimeImmutable $publishedAt, ?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): ?self
    {
        if (null === $publishedAt) {
            return null;
        }

        $notExpired = null !== $expiresAt && $expiresAt > $now;

        return match ($status) {
            'published' => $notExpired ? self::Available : self::Gone,
            'reserved' => $notExpired ? self::Reserved : self::Gone,
            'sold', 'rented', 'expired', 'archived' => self::Gone,
            default => null,
        };
    }
}
