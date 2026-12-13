<?php

declare(strict_types=1);

namespace App\Admin\Flags\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une regle de drapeau : (cle declaree en code, portee, valeur de portee) -> active ou non. `scope_value` vaut '' pour
 * la portee globale (colonne non nulle : la contrainte d'unicite couvre aussi le global). Les cles sont declarees dans
 * FeatureFlagCatalog : une ligne dont la cle n'est plus declaree est ignoree a l'evaluation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feature_flag')]
#[ORM\UniqueConstraint(name: 'uniq_feature_flag_rule', columns: ['flag_key', 'scope_type', 'scope_value'])]
class FeatureFlag
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\Column(length: 100)]
        private string $flagKey,
        #[ORM\Column(name: 'scope_type', length: 20, enumType: FlagScope::class)]
        private FlagScope $scope,
        #[ORM\Column(length: 100)]
        private string $scopeValue,
        #[ORM\Column]
        private bool $enabled,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $updatedBy = null,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getFlagKey(): string
    {
        return $this->flagKey;
    }

    public function getScope(): FlagScope
    {
        return $this->scope;
    }

    public function getScopeValue(): string
    {
        return $this->scopeValue;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function change(bool $enabled, \DateTimeImmutable $at, ?Uuid $by): void
    {
        $this->enabled = $enabled;
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
