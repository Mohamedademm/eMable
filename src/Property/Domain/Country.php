<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Pays (referentiel, donnees initiales idempotentes : ReferenceData). Code ISO 3166-1 alpha-2.
 */
#[ORM\Entity]
#[ORM\Table(name: 'country')]
#[ORM\UniqueConstraint(name: 'uniq_country_code', columns: ['code'])]
class Country
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\Column(length: 2)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
    ) {
        $this->id = ReferenceId::for('country', $code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): TranslatedName
    {
        return $this->name;
    }
}
