<?php

declare(strict_types=1);

namespace App\Property\Domain;

/**
 * Controle d'exhaustivite avant soumission (cahier §5.4 etape 2, §6) : une annonce soumise doit avoir
 * un responsable identifiable, une description minimale, un prix ou mode de prix, une localisation,
 * une surface, un contact, pas de lien externe (L2-i) et, quand la regle metier l'exige, au moins un media.
 *
 * Renvoie des CLES DE CHAMP (pour afficher une erreur par champ), jamais un texte.
 */
final class ListingCompleteness
{
    public const TITLE_MIN = 10;
    public const DESCRIPTION_MIN = 30;

    private const EXTERNAL_LINK = '~(?:https?://|ftp://|www\.|\b[a-z0-9-]+\.(?:com|net|org|info|biz|io|me|tn|fr|co)\b)~iu';

    /**
     * @param int  $mediaCount   nombre de medias attaches (module Media, tache 2.B)
     * @param bool $requireMedia regle metier : au moins un media (desactivee tant que les medias ne sont pas livres)
     *
     * @return list<string> champs manquants ou invalides (vide = complete)
     */
    public static function missingFields(Listing $listing, int $mediaCount = 0, bool $requireMedia = false): array
    {
        $property = $listing->getProperty();
        $missing = [];

        if (mb_strlen($listing->getTitle()) < self::TITLE_MIN) {
            $missing[] = 'title';
        }
        if (mb_strlen($listing->getDescription()) < self::DESCRIPTION_MIN) {
            $missing[] = 'description';
        }
        if (1 === preg_match(self::EXTERNAL_LINK, $listing->getTitle().' '.$listing->getDescription())) {
            $missing[] = 'external_links';
        }

        $area = PropertyCategory::Land === $property->getType()->getCategory() ? $property->getLandArea() : ($property->getLivingArea() ?? $property->getLandArea());
        if (null === $area) {
            $missing[] = 'area';
        }
        if (PropertyCategory::Residential === $property->getType()->getCategory() && null === $property->getRooms()) {
            $missing[] = 'rooms';
        }
        if (!$property->getType()->isActive()) {
            $missing[] = 'type';
        }

        if ($property->getOwner()->isClosed()) {
            $missing[] = 'owner';
        }
        if (null === $listing->getContactPhone() && null === $listing->getContactEmail()) {
            $missing[] = 'contact';
        }
        if ($requireMedia && $mediaCount < 1) {
            $missing[] = 'media';
        }

        return $missing;
    }
}
