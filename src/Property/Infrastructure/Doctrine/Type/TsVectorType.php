<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Colonne PostgreSQL tsvector (recherche plein texte, Lot 4). Maintenue par un trigger SQL,
 * jamais ecrite par l'application : le type ne sert qu'a l'introspection du schema.
 */
final class TsVectorType extends Type
{
    public const NAME = 'tsvector';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'TSVECTOR';
    }
}
