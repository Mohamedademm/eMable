<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Flags;

use App\Admin\Flags\Application\FeatureFlagCatalog;
use App\Admin\Flags\Application\FeatureFlagError;
use App\Admin\Flags\Application\FeatureFlags;
use App\Admin\Flags\Application\FlagContext;
use App\Admin\Flags\Domain\FeatureFlag;
use App\Admin\Flags\Domain\FlagScope;
use App\Admin\Flags\Infrastructure\FeatureFlagRepository;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\Admin\Support\RecordingLogger;
use App\Tests\Integration\Admin\Support\ThrowingCache;
use App\Tests\Integration\DatabaseTestCase;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * L3-j : drapeaux FERMES par defaut, regles par portee, modification auditee avec avant/apres, cache invalide.
 */
final class FeatureFlagsTest extends DatabaseTestCase
{
    private FeatureFlags $flags;
    private Uuid $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $cache = self::getContainer()->get('cache.app');
        $cache->delete(FeatureFlags::CACHE_KEY);
        $this->flags = $this->build($cache);
        $this->actor = Uuid::v7();
    }

    private function build(CacheInterface $cache, ?FeatureFlagRepository $repository = null, ?RecordingLogger $logger = null): FeatureFlags
    {
        return new FeatureFlags(
            $repository ?? new FeatureFlagRepository($this->em),
            new FeatureFlagCatalog(['monetization', 'cms']),
            $cache,
            $this->em,
            self::getContainer()->get(AuditLogger::class),
            new NativeClock(),
            $logger ?? new RecordingLogger(),
        );
    }

    public function testAnyReadFailureFailsClosedAndIsLogged(): void
    {
        // Une regle « activee » existe, mais la lecture echoue avec une exception NON-DBAL : tout est desactive, et on le sait.
        $this->flags->set('cms', true, FlagScope::Global, '', $this->actor);
        self::assertTrue($this->flags->isEnabled('cms'));

        $logger = new RecordingLogger();
        $broken = $this->build(new ThrowingCache(), null, $logger);

        self::assertFalse($broken->isEnabled('cms'));
        self::assertFalse($broken->isEnabled('monetization'));
        self::assertSame([], $broken->rules());
        self::assertGreaterThanOrEqual(1, $logger->countAt('error'), 'Un echec de lecture ne doit jamais etre silencieux.');
    }

    public function testConcurrentFirstInsertionDoesNotFailNorCloseTheEntityManager(): void
    {
        // La regle existe deja (inseree par une requete concurrente) mais la lecture du service ne l'a pas vue.
        $this->connection->executeStatement(
            "INSERT INTO feature_flag (id, flag_key, scope_type, scope_value, enabled, updated_at) VALUES (:id, 'cms', 'global', '', TRUE, NOW())",
            ['id' => Uuid::v7()->toRfc4122()],
        );
        $stale = new class($this->em) extends FeatureFlagRepository {
            private bool $first = true;

            public function findRule(string $key, FlagScope $scope, string $scopeValue): ?FeatureFlag
            {
                if ($this->first) {
                    $this->first = false;

                    return null;
                }

                return parent::findRule($key, $scope, $scopeValue);
            }
        };
        $flags = $this->build(self::getContainer()->get('cache.app'), $stale);

        $flags->set('cms', false, FlagScope::Global, '', $this->actor);

        self::assertTrue($this->em->isOpen(), 'L\'EntityManager ne doit pas etre ferme.');
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM feature_flag WHERE flag_key = 'cms'"));
        self::assertFalse((bool) $this->connection->fetchOne("SELECT enabled FROM feature_flag WHERE flag_key = 'cms'"));
        self::assertFalse($flags->isEnabled('cms'));
        $context = json_decode((string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'admin.flag.changed' AND actor_id = :a", ['a' => $this->actor->toRfc4122()]), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame(true, $context['before'], 'L\'audit porte l\'etat reel avant la modification.');
        self::assertSame(false, $context['after']);
    }

    public function testUnknownFlagIsDisabled(): void
    {
        // Une ligne « activee » existe en base pour une cle NON declaree en code : elle est ignoree.
        $this->connection->executeStatement(
            "INSERT INTO feature_flag (id, flag_key, scope_type, scope_value, enabled, updated_at) VALUES (:id, 'ghost_module', 'global', '', TRUE, NOW())",
            ['id' => Uuid::v7()->toRfc4122()],
        );

        self::assertFalse($this->flags->isEnabled('ghost_module'));
        self::assertFalse($this->flags->isEnabled(''));
        self::assertFalse($this->flags->isEnabled('GHOST_MODULE'));
    }

    public function testDeclaredFlagWithoutRuleIsDisabled(): void
    {
        self::assertFalse($this->flags->isEnabled('monetization'));
        self::assertFalse($this->flags->isEnabled('monetization', new FlagContext('0198f000-0000-7000-8000-000000000001', ['ROLE_ADMIN'], 'TN')));
    }

    public function testUnknownKeyCannotBeSet(): void
    {
        $this->expectException(FeatureFlagError::class);

        $this->flags->set('ghost_module', true, FlagScope::Global, '', $this->actor);
    }

    public function testGlobalRuleThenImmediateInvalidationOfTheCache(): void
    {
        self::assertFalse($this->flags->isEnabled('cms')); // met le resultat en cache
        $this->flags->set('cms', true, FlagScope::Global, '', $this->actor);
        self::assertTrue($this->flags->isEnabled('cms'));
        $this->flags->set('cms', false, FlagScope::Global, '', $this->actor);
        self::assertFalse($this->flags->isEnabled('cms'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM feature_flag WHERE flag_key = 'cms'"), 'Une regle par (cle, portee, valeur).');
    }

    public function testScopedRulesOverrideTheGlobalOne(): void
    {
        $org = '0198f000-0000-7000-8000-0000000000aa';
        $otherOrg = '0198f000-0000-7000-8000-0000000000bb';
        $this->flags->set('monetization', true, FlagScope::Global, '', $this->actor);
        $this->flags->set('monetization', false, FlagScope::Organization, $org, $this->actor);
        $this->flags->set('monetization', false, FlagScope::Country, 'fr', $this->actor);
        $this->flags->set('cms', false, FlagScope::Global, '', $this->actor);
        $this->flags->set('cms', true, FlagScope::Role, 'ROLE_ADMIN', $this->actor);

        self::assertTrue($this->flags->isEnabled('monetization'));
        self::assertFalse($this->flags->isEnabled('monetization', new FlagContext($org)));
        self::assertTrue($this->flags->isEnabled('monetization', new FlagContext($otherOrg)));
        self::assertFalse($this->flags->isEnabled('monetization', new FlagContext(null, [], 'FR')));
        self::assertTrue($this->flags->isEnabled('monetization', new FlagContext(null, [], 'TN')));
        // L'organisation prime sur le pays.
        $this->flags->set('monetization', true, FlagScope::Organization, $org, $this->actor);
        self::assertTrue($this->flags->isEnabled('monetization', new FlagContext($org, [], 'FR')));
        // Role : actif seulement pour ce role.
        self::assertTrue($this->flags->isEnabled('cms', new FlagContext(null, ['ROLE_USER', 'ROLE_ADMIN'])));
        self::assertFalse($this->flags->isEnabled('cms', new FlagContext(null, ['ROLE_USER'])));
        self::assertFalse($this->flags->isEnabled('cms'));
    }

    public function testDisablingRuleWinsAmongSeveralApplicableRoleRules(): void
    {
        $this->flags->set('cms', true, FlagScope::Role, 'ROLE_ADMIN', $this->actor);
        $this->flags->set('cms', false, FlagScope::Role, 'ROLE_SUPPORT', $this->actor);

        self::assertFalse($this->flags->isEnabled('cms', new FlagContext(null, ['ROLE_ADMIN', 'ROLE_SUPPORT'])));
        self::assertTrue($this->flags->isEnabled('cms', new FlagContext(null, ['ROLE_ADMIN'])));
    }

    public function testChangeIsAuditedWithBeforeAndAfter(): void
    {
        $this->flags->set('monetization', true, FlagScope::Global, '', $this->actor);
        $this->flags->set('monetization', false, FlagScope::Global, '', $this->actor);

        $rows = $this->connection->fetchAllAssociative(
            "SELECT context, subject_id, actor_id FROM audit_log WHERE action = 'admin.flag.changed' AND actor_id = :a ORDER BY id",
            ['a' => $this->actor->toRfc4122()],
        );
        self::assertCount(2, $rows);
        $first = json_decode((string) $rows[0]['context'], true, 8, \JSON_THROW_ON_ERROR);
        $second = json_decode((string) $rows[1]['context'], true, 8, \JSON_THROW_ON_ERROR);
        self::assertEquals(['flag' => 'monetization', 'scope' => 'global', 'scope_value' => '', 'before' => null, 'after' => true], $first);
        self::assertEquals(['flag' => 'monetization', 'scope' => 'global', 'scope_value' => '', 'before' => true, 'after' => false], $second);
        self::assertSame('monetization', $rows[0]['subject_id']);
    }

    public function testInvalidScopeValuesAreRefused(): void
    {
        foreach ([
            [FlagScope::Global, 'x'],
            [FlagScope::Role, ''],
            [FlagScope::Role, 'admin'],
            [FlagScope::Organization, 'not-a-uuid'],
            [FlagScope::Country, 'TUN'],
            [FlagScope::Country, ''],
        ] as [$scope, $value]) {
            try {
                $this->flags->set('cms', true, $scope, $value, $this->actor);
                self::fail(\sprintf('Portee %s « %s » acceptee.', $scope->value, $value));
            } catch (FeatureFlagError $error) {
                self::assertSame('admin.flags.error.invalid_scope', $error->getErrorCode());
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM feature_flag'));
    }

    public function testDatabaseRefusesIncoherentScopeRows(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessageMatches('/feature_flag_scope_valid/');

        $this->connection->executeStatement(
            "INSERT INTO feature_flag (id, flag_key, scope_type, scope_value, enabled, updated_at) VALUES (:id, 'cms', 'global', 'FR', TRUE, NOW())",
            ['id' => Uuid::v7()->toRfc4122()],
        );
    }
}
