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

    /**
     * Lien externe, apres normalisation (voir normalize()) : schema, "www.", raccourcisseur connu (meme sans chemin),
     * domaine d'un TLD courant, ou motif generique "domaine.tld/" (n'importe quel TLD, suivi d'un chemin).
     */
    private const EXTERNAL_LINK = '~(?:https?://|ftp://|www\.'
        .'|\b(?:bit\.ly|t\.co|tinyurl\.com|goo\.gl|cutt\.ly|is\.gd|ow\.ly|rb\.gy|rebrand\.ly|shorturl\.at|tiny\.cc|wa\.me|t\.me|lnkd\.in|buff\.ly|v\.gd)\b'
        .'|\b[a-z0-9-]+\.(?:com|net|org|info|biz|io|me|tn|fr|co)\b'
        .'|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24}/)~iu';

    /**
     * Domaine NU (sans chemin) d'un TLD generique ou geographique souvent utilise pour rediriger : "evil.shop", "evil.app".
     * Verifie SEULEMENT a la demande (containsExternalLink($text, true)) : l'appliquer aux descriptions d'annonces
     * donnerait des faux positifs sur "120 m2.Site calme" (point sans espace).
     */
    private const BARE_DOMAIN = '~\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:shop|app|store|online|site|website|xyz|top|click|link|live|club|vip|work|dev|page|tech|cloud|icu|buzz|monster|cc|ws|ly|ru|cn|ma|dz|ae|sa|eu|us|uk|de|es|it|pro|digital|space|fun|today|world|agency|company|email|network|zone|services|solutions|ninja|rocks|gq|ml|tk|cf|ga|info|biz|com|net|org|io|me|tn|fr|co)\b~iu';

    /** Caracteres de format (Cf : zero-width, soft hyphen, BOM, marques et controles bidi...) : invisibles, ils cachent un lien. */
    private const FORMAT_CHARS = '~\p{Cf}+~u';

    /** Controles bidi d'integration, de remplacement et d'isolation (U+202A-202E, U+2066-2069) : usurpation d'affichage. */
    private const BIDI_CONTROLS = '~[\x{202A}-\x{202E}\x{2066}-\x{2069}]~u';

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
        // Titre et nom de contact sont mono-ligne : un controle bidi y masque ou inverse le texte affiche.
        if (1 === preg_match(self::BIDI_CONTROLS, $listing->getTitle())) {
            $missing[] = 'title';
        }
        // Le nom de contact est affiche comme le titre : meme controle de lien externe.
        $visibleText = $listing->getTitle()."\n".$listing->getDescription()."\n".($listing->getContactName() ?? '');
        if (self::containsExternalLink($visibleText)) {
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
        if (null === $listing->getContactPhone() && null === $listing->getContactEmail()
            || 1 === preg_match(self::BIDI_CONTROLS, $listing->getContactName() ?? '')) {
            $missing[] = 'contact';
        }
        if ($requireMedia && $mediaCount < 1) {
            $missing[] = 'media';
        }

        return array_values(array_unique($missing));
    }

    /**
     * Detection d'un lien externe, publique pour que TOUT texte libre affiche a un tiers (annonce, motif de moderation,
     * e-mail) applique la meme regle robuste : texte normalise (NFKC, caracteres invisibles retires, points ideographiques),
     * schema, "www.", raccourcisseur connu, domaine d'un TLD courant, "domaine.tld/chemin".
     *
     * @param bool $bareDomains vrai : refuse aussi un domaine nu d'un TLD generique (evil.shop). Heuristique : une liste
     *                          de TLD, pas la liste publique ; "le prix.fr" est donc un lien (".fr" est un vrai domaine).
     */
    public static function containsExternalLink(string $text, bool $bareDomains = false): bool
    {
        $normalized = self::normalize($text);

        return 1 === preg_match(self::EXTERNAL_LINK, $normalized) || ($bareDomains && 1 === preg_match(self::BARE_DOMAIN, $normalized));
    }

    /**
     * Forme comparable pour detecter un lien deguise : NFKC (pleine chasse, ligatures, formes de compatibilite),
     * sans caracteres de format invisibles, points ideographiques ramenes a ".".
     */
    private static function normalize(string $text): string
    {
        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        $text = false === $normalized ? $text : $normalized;

        return str_replace(['。', '｡', '․'], '.', (string) preg_replace(self::FORMAT_CHARS, '', $text));
    }
}
