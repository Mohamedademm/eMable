<?php

declare(strict_types=1);

namespace App\Shared\Domain\I18n;

use Doctrine\ORM\Mapping as ORM;

/**
 * Nom traduit FR/AR/EN stocke en trois colonnes (name_fr, name_ar, name_en) :
 * triable et indexable en SQL, sans table de traductions. Les trois langues sont obligatoires.
 */
#[ORM\Embeddable]
final class TranslatedName
{
    public const LOCALES = ['fr', 'ar', 'en'];

    #[ORM\Column(length: 160)]
    private string $fr;

    #[ORM\Column(length: 160)]
    private string $ar;

    #[ORM\Column(length: 160)]
    private string $en;

    public function __construct(string $fr, string $ar, string $en)
    {
        foreach ([$fr, $ar, $en] as $name) {
            if ('' === trim($name) || mb_strlen($name) > 160) {
                throw new \InvalidArgumentException('A translated name needs a non-empty value (160 characters max) in fr, ar and en.');
            }
        }

        $this->fr = trim($fr);
        $this->ar = trim($ar);
        $this->en = trim($en);
    }

    /**
     * Langue inconnue => francais (langue par defaut du produit).
     */
    public function for(string $locale): string
    {
        return match ($locale) {
            'ar' => $this->ar,
            'en' => $this->en,
            default => $this->fr,
        };
    }

    public function fr(): string
    {
        return $this->fr;
    }

    public function ar(): string
    {
        return $this->ar;
    }

    public function en(): string
    {
        return $this->en;
    }
}
