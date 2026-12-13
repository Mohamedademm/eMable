<?php

declare(strict_types=1);

namespace App\Admin\Settings\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Valeur d'un parametre applicatif (L3-i), cle declaree dans SettingCatalog, valeur serialisee en texte.
 * Aucun secret en base au Lot 3 : les secrets restent des variables d'environnement.
 */
#[ORM\Entity]
#[ORM\Table(name: 'setting')]
class Setting
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'setting_key', length: 100)]
        private string $settingKey,
        #[ORM\Column(type: Types::TEXT)]
        private string $value,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        private ?Uuid $updatedBy = null,
    ) {
    }

    public function getSettingKey(): string
    {
        return $this->settingKey;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function change(string $value, \DateTimeImmutable $at, ?Uuid $by): void
    {
        $this->value = $value;
        $this->updatedAt = $at;
        $this->updatedBy = $by;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
