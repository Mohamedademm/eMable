<?php

declare(strict_types=1);

namespace App\Admin\Settings\Infrastructure;

use App\Admin\Settings\Domain\Setting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

class SettingRepository
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function find(string $key): ?Setting
    {
        return $this->entityManager->find(Setting::class, $key);
    }

    /**
     * @return array<string, string> cle => valeur serialisee
     */
    public function allValues(): array
    {
        $values = [];
        foreach ($this->entityManager->getRepository(Setting::class)->findAll() as $setting) {
            $values[$setting->getSettingKey()] = $setting->getValue();
        }

        return $values;
    }

    /**
     * Insertion atomique de la PREMIERE valeur d'une cle : une requete concurrente qui l'a deja inseree ne leve aucune
     * violation d'unicite (ON CONFLICT DO NOTHING) et ne ferme pas l'EntityManager.
     *
     * @return bool true si la ligne a ete inseree, false si la cle existait deja
     */
    public function insertIfAbsent(string $key, string $value, \DateTimeImmutable $at, ?Uuid $by): bool
    {
        return 1 === $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO setting (setting_key, value, updated_at, updated_by) VALUES (:key, :value, :at, :by) ON CONFLICT (setting_key) DO NOTHING',
            ['key' => $key, 'value' => $value, 'at' => $at->format('Y-m-d H:i:sP'), 'by' => $by?->toRfc4122()],
        );
    }
}
