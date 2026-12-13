<?php

declare(strict_types=1);

namespace App\Admin\Settings\Application;

use App\Admin\Settings\Domain\SettingType;
use App\Admin\Settings\Infrastructure\SettingRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Lecture (cache 60 s, cache.app) et ecriture AUDITEE des parametres declares (L3-i). Une valeur stockee devenue
 * invalide (bornes resserrees depuis) ou une lecture en echec retombe sur la valeur par defaut. Ecriture : validation
 * stricte (type, bornes), ancienne et nouvelle valeur dans l'audit (valeur d'un parametre secret : masquee), meme
 * transaction que la modification.
 *
 * Un parametre SECRET n'entre JAMAIS dans cache.app (le cache n'est pas chiffre) : il est relu en base a chaque lecture.
 * Echec ferme sur TOUTE Throwable de lecture (journalisee) : les valeurs par defaut s'appliquent. Ecriture : insertion
 * atomique de la premiere valeur (ON CONFLICT DO NOTHING) ; une requete concurrente qui a insere la meme cle ne
 * provoque ni violation d'unicite, ni EntityManager ferme, ni 500 (la derniere ecriture l'emporte).
 */
final class Settings
{
    public const CACHE_KEY = 'admin.settings.values';
    public const CACHE_TTL = 60;
    public const MASKED = '[masked]';

    public function __construct(
        private readonly SettingRepository $repository,
        private readonly SettingCatalog $catalog,
        private readonly CacheInterface $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SettingError cle non declaree
     */
    public function get(string $key): string|int|bool
    {
        $definition = $this->catalog->get($key) ?? throw SettingError::unknownKey($key);

        $raw = $this->rawValue($definition, $this->storedValues());
        if (null !== $raw) {
            try {
                return $this->parse($definition, $raw);
            } catch (SettingError) {
                // Valeur stockee devenue invalide : le defaut s'applique (jamais une valeur hors bornes).
            }
        }

        return $this->parse($definition, $definition->default);
    }

    /**
     * Valeur a afficher : jamais celle d'un parametre secret.
     *
     * @return list<array{definition: SettingDefinition, display: ?string, isDefault: bool}>
     */
    public function describeAll(): array
    {
        $stored = $this->storedValues();
        $rows = [];
        foreach ($this->catalog->all() as $definition) {
            $raw = $this->rawValue($definition, $stored);
            $rows[] = [
                'definition' => $definition,
                'display' => $definition->secret ? null : ($raw ?? $definition->default),
                'isDefault' => null === $raw,
            ];
        }

        return $rows;
    }

    /**
     * @throws SettingError cle non declaree, type ou bornes non respectes
     */
    public function set(string $key, string $raw, Uuid $actorId): void
    {
        $definition = $this->catalog->get($key) ?? throw SettingError::unknownKey($key);
        $normalised = $this->normalise($definition, $raw);

        $now = $this->clock->now();
        $this->entityManager->wrapInTransaction(function () use ($key, $definition, $normalised, $actorId, $now): void {
            $setting = $this->repository->find($key);
            $before = $setting?->getValue() ?? $definition->default;
            if (null === $setting && !$this->repository->insertIfAbsent($key, $normalised, $now, $actorId)) {
                // Course a la premiere insertion : une requete concurrente vient de creer la cle ; on la modifie.
                $setting = $this->repository->find($key) ?? throw new \LogicException('Setting vanished after a conflicting insert.');
                $before = $setting->getValue();
            }
            $setting?->change($normalised, $now, $actorId);

            $this->audit->record('admin.setting.changed', $actorId, subjectType: 'setting', subjectId: $key, context: [
                'setting' => $key,
                'before' => $definition->secret ? self::MASKED : $before,
                'after' => $definition->secret ? self::MASKED : $normalised,
            ]);
            $this->entityManager->flush();
        });
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * Valeurs en cache, SANS les parametres secrets (jamais ecrits dans cache.app).
     *
     * @return array<string, string>
     */
    private function storedValues(): array
    {
        try {
            return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $item->expiresAfter(self::CACHE_TTL);

                return array_filter(
                    $this->repository->allValues(),
                    fn (string $key): bool => !($this->catalog->get($key)->secret ?? false),
                    \ARRAY_FILTER_USE_KEY,
                );
            });
        } catch (\Throwable $error) {
            // Echec ferme : les valeurs par defaut s'appliquent. Journalise (jamais silencieux).
            $this->logger->error('Settings unreadable: declared defaults apply.', ['exception' => $error]);

            return [];
        }
    }

    /**
     * @param array<string, string> $stored valeurs du cache (sans secrets)
     */
    private function rawValue(SettingDefinition $definition, array $stored): ?string
    {
        if (!$definition->secret) {
            return $stored[$definition->key] ?? null;
        }

        try {
            return $this->repository->find($definition->key)?->getValue();
        } catch (\Throwable $error) {
            $this->logger->error('Secret setting unreadable: declared default applies.', ['exception' => $error]);

            return null;
        }
    }

    private function normalise(SettingDefinition $definition, string $raw): string
    {
        $value = $this->parse($definition, $raw);

        return \is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }

    private function parse(SettingDefinition $definition, string $raw): string|int|bool
    {
        $key = $definition->key;
        $raw = trim($raw);

        switch ($definition->type) {
            case SettingType::Int:
                if (1 !== preg_match('/^-?[0-9]{1,10}$/D', $raw)) {
                    throw SettingError::invalidValue($key);
                }
                $int = (int) $raw;
                if ((null !== $definition->min && $int < $definition->min) || (null !== $definition->max && $int > $definition->max)) {
                    throw SettingError::outOfRange($key, $definition->min, $definition->max);
                }

                return $int;
            case SettingType::Bool:
                return match ($raw) {
                    '1' => true,
                    '0' => false,
                    default => throw SettingError::invalidValue($key),
                };
            case SettingType::Email:
                if (\strlen($raw) > 254 || false === filter_var($raw, \FILTER_VALIDATE_EMAIL)) {
                    throw SettingError::invalidValue($key);
                }

                return $raw;
            case SettingType::Enum:
                if (!\in_array($raw, $definition->options, true)) {
                    throw SettingError::invalidValue($key);
                }

                return $raw;
            case SettingType::String:
                if (\strlen($raw) > 255 || 1 === preg_match('/[[:cntrl:]]/', $raw)) {
                    throw SettingError::invalidValue($key);
                }

                return $raw;
        }
    }
}
