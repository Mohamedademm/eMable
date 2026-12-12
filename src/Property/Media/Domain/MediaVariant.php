<?php

declare(strict_types=1);

namespace App\Property\Media\Domain;

/**
 * Variantes servies d'une image. "large" est l'image stockee a l'envoi (re-encodee, sans metadonnees) ;
 * les miniatures sont produites de facon asynchrone a partir d'elle.
 */
enum MediaVariant: string
{
    case Thumb = 'thumb';
    case Medium = 'medium';
    case Large = 'large';

    /** Cote maximal en pixels (null : taille stockee). */
    public function maxSide(): ?int
    {
        return match ($this) {
            self::Thumb => 320,
            self::Medium => 960,
            self::Large => null,
        };
    }

    /**
     * @return list<self> variantes produites par la tache asynchrone
     */
    public static function generated(): array
    {
        return [self::Thumb, self::Medium];
    }
}
