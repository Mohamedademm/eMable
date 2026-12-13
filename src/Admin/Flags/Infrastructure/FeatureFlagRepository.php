<?php

declare(strict_types=1);

namespace App\Admin\Flags\Infrastructure;

use App\Admin\Flags\Domain\FeatureFlag;
use App\Admin\Flags\Domain\FlagScope;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

class FeatureFlagRepository
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findRule(string $key, FlagScope $scope, string $scopeValue): ?FeatureFlag
    {
        return $this->entityManager->getRepository(FeatureFlag::class)->findOneBy([
            'flagKey' => $key,
            'scope' => $scope,
            'scopeValue' => $scopeValue,
        ]);
    }

    /**
     * @return list<FeatureFlag>
     */
    public function all(): array
    {
        return $this->entityManager->getRepository(FeatureFlag::class)->findBy([], ['flagKey' => 'ASC', 'scope' => 'ASC', 'scopeValue' => 'ASC']);
    }

    /**
     * Insertion atomique de la PREMIERE regle d'un triplet (cle, portee, valeur) : une requete concurrente qui l'a deja
     * inseree ne leve aucune violation d'unicite (ON CONFLICT DO NOTHING) et ne ferme pas l'EntityManager.
     *
     * @return bool true si la ligne a ete inseree, false si la regle existait deja
     */
    public function insertIfAbsent(string $key, FlagScope $scope, string $scopeValue, bool $enabled, \DateTimeImmutable $at, ?Uuid $by): bool
    {
        return 1 === $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO feature_flag (id, flag_key, scope_type, scope_value, enabled, updated_at, updated_by) VALUES (:id, :key, :scope, :value, :enabled, :at, :by) ON CONFLICT (flag_key, scope_type, scope_value) DO NOTHING',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'key' => $key,
                'scope' => $scope->value,
                'value' => $scopeValue,
                'enabled' => $enabled,
                'at' => $at->format('Y-m-d H:i:sP'),
                'by' => $by?->toRfc4122(),
            ],
            ['enabled' => ParameterType::BOOLEAN],
        );
    }
}
