<?php

declare(strict_types=1);

namespace App\Admin\Flags\Application;

use App\Admin\Flags\Domain\FlagScope;
use App\Admin\Flags\Infrastructure\FeatureFlagRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Drapeaux de fonctionnalite (L3-j), FERMES PAR DEFAUT : une cle non declaree (FeatureFlagCatalog), une cle sans regle
 * applicable ou une lecture en echec = desactive. Priorite des regles : organisation, role, pays, global. Entre
 * plusieurs regles de role applicables, une regle « desactive » l'emporte. Lecture mise en cache 30 s (cache.app),
 * invalidee a chaque modification. Un drapeau n'est JAMAIS un controle d'acces : la permission reste verifiee.
 *
 * Echec FERME sur TOUTE Throwable de lecture (base, cache, hydratation : pas seulement DBAL), journalisee en erreur :
 * aucune regle n'est alors connue, donc tout drapeau est desactive. Ecriture : insertion atomique (ON CONFLICT DO NOTHING)
 * de la premiere regle ; une requete concurrente qui a insere la meme regle entre la lecture et l'ecriture ne provoque
 * ni violation d'unicite, ni EntityManager ferme, ni 500 : la derniere ecriture l'emporte, avec l'etat reel avant/apres.
 */
final class FeatureFlags
{
    public const CACHE_KEY = 'admin.feature_flags.rules';
    public const CACHE_TTL = 30;

    public function __construct(
        private readonly FeatureFlagRepository $repository,
        private readonly FeatureFlagCatalog $catalog,
        private readonly CacheInterface $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isEnabled(string $key, ?FlagContext $context = null): bool
    {
        if (!$this->catalog->has($key)) {
            return false;
        }

        $rules = $this->rules()[$key] ?? [];
        $context ??= new FlagContext();

        $byScope = ['organization' => [], 'role' => [], 'country' => [], 'global' => []];
        foreach ($rules as $rule) {
            $byScope[$rule['scope']][] = $rule;
        }

        $matching = [
            'organization' => array_filter($byScope['organization'], static fn (array $r): bool => null !== $context->organizationId && $r['value'] === strtolower($context->organizationId)),
            'role' => array_filter($byScope['role'], static fn (array $r): bool => \in_array($r['value'], $context->roles, true)),
            'country' => array_filter($byScope['country'], static fn (array $r): bool => null !== $context->country && $r['value'] === strtoupper($context->country)),
            'global' => $byScope['global'],
        ];

        foreach ($matching as $found) {
            if ([] === $found) {
                continue;
            }

            // Plusieurs regles applicables a la meme portee : une regle « desactive » l'emporte (echec ferme).
            foreach ($found as $rule) {
                if (!$rule['enabled']) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Cree ou modifie une regle ; l'ancienne et la nouvelle valeur sont inscrites a l'audit dans la meme transaction.
     *
     * @throws FeatureFlagError cle inconnue ou portee invalide
     */
    public function set(string $key, bool $enabled, FlagScope $scope, string $scopeValue, Uuid $actorId): void
    {
        if (!$this->catalog->has($key)) {
            throw FeatureFlagError::unknownKey($key);
        }
        $scopeValue = $this->normaliseScopeValue($scope, $scopeValue);

        $now = $this->clock->now();
        $this->entityManager->wrapInTransaction(function () use ($key, $enabled, $scope, $scopeValue, $actorId, $now): void {
            $rule = $this->repository->findRule($key, $scope, $scopeValue);
            $before = $rule?->isEnabled();
            if (null === $rule && !$this->repository->insertIfAbsent($key, $scope, $scopeValue, $enabled, $now, $actorId)) {
                // Course a la premiere insertion : une requete concurrente vient de creer la regle ; on la modifie.
                $rule = $this->repository->findRule($key, $scope, $scopeValue) ?? throw new \LogicException('Feature flag rule vanished after a conflicting insert.');
                $before = $rule->isEnabled();
            }
            $rule?->change($enabled, $now, $actorId);

            $this->audit->record('admin.flag.changed', $actorId, subjectType: 'feature_flag', subjectId: $key, context: [
                'flag' => $key,
                'scope' => $scope->value,
                'scope_value' => $scopeValue,
                'before' => $before,
                'after' => $enabled,
            ]);
            $this->entityManager->flush();
        });
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * @return array<string, list<array{scope: string, value: string, enabled: bool}>>
     */
    public function rules(): array
    {
        try {
            return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $item->expiresAfter(self::CACHE_TTL);
                $rules = [];
                foreach ($this->repository->all() as $flag) {
                    $rules[$flag->getFlagKey()][] = [
                        'scope' => $flag->getScope()->value,
                        'value' => $flag->getScopeValue(),
                        'enabled' => $flag->isEnabled(),
                    ];
                }

                return $rules;
            });
        } catch (\Throwable $error) {
            // Echec ferme : sans regles lisibles, tout drapeau est desactive. Journalise (jamais silencieux).
            $this->logger->error('Feature flags unreadable: every flag is treated as disabled.', ['exception' => $error]);

            return [];
        }
    }

    private function normaliseScopeValue(FlagScope $scope, string $value): string
    {
        $value = trim($value);

        return match ($scope) {
            FlagScope::Global => '' === $value ? '' : throw FeatureFlagError::invalidScope(),
            FlagScope::Role => 1 === preg_match('/^ROLE_[A-Z_]{1,40}$/D', $value) ? $value : throw FeatureFlagError::invalidScope(),
            FlagScope::Organization => 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $value) ? strtolower($value) : throw FeatureFlagError::invalidScope(),
            FlagScope::Country => 1 === preg_match('/^[A-Za-z]{2}$/D', $value) ? strtoupper($value) : throw FeatureFlagError::invalidScope(),
        };
    }
}
