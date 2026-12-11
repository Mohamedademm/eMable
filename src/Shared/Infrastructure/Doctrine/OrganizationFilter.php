<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\OrganizationOwned;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Filtre SQL d'isolation multi-organisation (L1-b), premiere barriere ;
 * les Voters sont la seconde. Ne s'applique qu'aux entites OrganizationOwned.
 *
 * Ferme par defaut : filtre actif sans parametre => aucune ligne (1 = 0).
 * Activation : OrganizationFilterControl (jamais directement).
 */
final class OrganizationFilter extends SQLFilter
{
    public const NAME = 'organization';
    public const PARAMETER = 'organization_id';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (!is_a($targetEntity->getName(), OrganizationOwned::class, true)) {
            return '';
        }

        if (!$this->hasParameter(self::PARAMETER)) {
            return '1 = 0';
        }

        return \sprintf('%s.%s = %s', $targetTableAlias, self::organizationColumn($targetEntity), $this->getParameter(self::PARAMETER));
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private static function organizationColumn(ClassMetadata $metadata): string
    {
        if ($metadata->hasAssociation(OrganizationOwned::ORGANIZATION_ASSOCIATION)) {
            return $metadata->getSingleAssociationJoinColumnName(OrganizationOwned::ORGANIZATION_ASSOCIATION);
        }

        if ($metadata->hasField(OrganizationOwned::ORGANIZATION_FIELD)) {
            return $metadata->getColumnName(OrganizationOwned::ORGANIZATION_FIELD);
        }

        throw new \LogicException(\sprintf('%s implements OrganizationOwned but maps neither "%s" nor "%s".', $metadata->getName(), OrganizationOwned::ORGANIZATION_ASSOCIATION, OrganizationOwned::ORGANIZATION_FIELD));
    }
}
