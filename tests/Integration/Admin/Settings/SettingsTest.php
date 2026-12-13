<?php

declare(strict_types=1);

namespace App\Tests\Integration\Admin\Settings;

use App\Admin\Settings\Application\SettingCatalog;
use App\Admin\Settings\Application\SettingDefinition;
use App\Admin\Settings\Application\SettingError;
use App\Admin\Settings\Application\Settings;
use App\Admin\Settings\Domain\Setting;
use App\Admin\Settings\Domain\SettingType;
use App\Admin\Settings\Infrastructure\SettingRepository;
use App\Property\Media\Domain\MediaPolicy;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\Admin\Support\RecordingLogger;
use App\Tests\Integration\Admin\Support\ThrowingCache;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * L3-i : parametres declares en code, valeurs typees et bornees, ecriture auditee avant/apres, secrets masques.
 */
final class SettingsTest extends DatabaseTestCase
{
    /** Valeur de test d'un parametre SECRET : ne doit apparaitre ni dans l'audit, ni dans la description affichee. */
    private const SECRET_VALUE = 'zz-test-only-secret-value-91ab';

    private CacheInterface $cache;
    private Uuid $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $cache = self::getContainer()->get('cache.app');
        $this->cache = $cache;
        $this->cache->delete(Settings::CACHE_KEY);
        $this->actor = Uuid::v7();
    }

    public function testSecretValuesAreMaskedInAudit(): void
    {
        $settings = $this->settings(new SettingCatalog([
            new SettingDefinition('integration.token', SettingType::String, '', secret: true),
        ]));

        $settings->set('integration.token', self::SECRET_VALUE, $this->actor);
        $settings->set('integration.token', self::SECRET_VALUE.'-v2', $this->actor);

        $rows = $this->connection->fetchAllAssociative(
            "SELECT context::text AS context FROM audit_log WHERE action = 'admin.setting.changed' AND actor_id = :a",
            ['a' => $this->actor->toRfc4122()],
        );
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertStringNotContainsString(self::SECRET_VALUE, (string) $row['context']);
            $context = json_decode((string) $row['context'], true, 8, \JSON_THROW_ON_ERROR);
            self::assertSame(Settings::MASKED, $context['before']);
            self::assertSame(Settings::MASKED, $context['after']);
        }

        // L'ecran ne recoit jamais la valeur d'un secret.
        $described = $settings->describeAll();
        self::assertNull($described[0]['display']);
        self::assertStringNotContainsString(self::SECRET_VALUE, serialize(array_map(static fn (array $r): mixed => $r['display'], $described)));
    }

    public function testChangeIsAuditedWithBeforeAndAfter(): void
    {
        $settings = $this->settings();
        $settings->set('listing.expiry_days', '60', $this->actor);
        $settings->set('listing.expiry_days', '45', $this->actor);

        $rows = $this->connection->fetchAllAssociative(
            "SELECT context, subject_id FROM audit_log WHERE action = 'admin.setting.changed' AND actor_id = :a ORDER BY id",
            ['a' => $this->actor->toRfc4122()],
        );
        self::assertCount(2, $rows);
        self::assertEquals(['setting' => 'listing.expiry_days', 'before' => '90', 'after' => '60'], json_decode((string) $rows[0]['context'], true, 8, \JSON_THROW_ON_ERROR));
        self::assertEquals(['setting' => 'listing.expiry_days', 'before' => '60', 'after' => '45'], json_decode((string) $rows[1]['context'], true, 8, \JSON_THROW_ON_ERROR));
        self::assertSame('listing.expiry_days', $rows[0]['subject_id']);
    }

    public function testDefaultsThenStoredValueWithImmediateCacheInvalidation(): void
    {
        $settings = $this->settings();
        self::assertSame(90, $settings->get('listing.expiry_days'));
        self::assertSame('fr', $settings->get('app.default_locale'));

        $settings->set('listing.expiry_days', '30', $this->actor);
        self::assertSame(30, $settings->get('listing.expiry_days'));
        $settings->set('app.default_locale', 'ar', $this->actor);
        self::assertSame('ar', $settings->get('app.default_locale'));
    }

    public function testStoredValueBecomingInvalidFallsBackToTheDefault(): void
    {
        $this->connection->executeStatement("INSERT INTO setting (setting_key, value, updated_at) VALUES ('listing.expiry_days', '99999', NOW())");

        self::assertSame(90, $this->settings()->get('listing.expiry_days'));
    }

    public function testInvalidValuesAreRefusedAndNothingIsWritten(): void
    {
        $settings = $this->settings();
        foreach ([
            ['listing.expiry_days', '6'],
            ['listing.expiry_days', '366'],
            ['listing.expiry_days', 'abc'],
            ['listing.expiry_days', '12.5'],
            ['listing.expiry_days', ''],
            ['app.default_locale', 'de'],
            ['mail.sender_address', "x@example.test\r\nBcc: spy@example.test"],
            ['mail.sender_address', 'not-an-address'],
            ['media.max_photos', (string) (MediaPolicy::MAX_PER_LISTING + 1)],
            ['media.max_photo_bytes', (string) (MediaPolicy::MAX_BYTES + 1)],
            ['unknown.key', '1'],
        ] as [$key, $value]) {
            try {
                $settings->set($key, $value, $this->actor);
                self::fail(\sprintf('Valeur « %s » acceptee pour %s.', $value, $key));
            } catch (SettingError) {
                // attendu
            }
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM setting'));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.setting.changed' AND actor_id = :a", ['a' => $this->actor->toRfc4122()]));
    }

    public function testUnknownKeyCannotBeRead(): void
    {
        $this->expectException(SettingError::class);

        $this->settings()->get('does.not.exist');
    }

    public function testLot3CatalogDeclaresNoSecretAndKeepsTechnicalLimits(): void
    {
        foreach ((new SettingCatalog())->all() as $definition) {
            self::assertFalse($definition->secret, $definition->key.' : aucun secret en base au Lot 3.');
        }
        $photos = (new SettingCatalog())->get('media.max_photos');
        self::assertNotNull($photos);
        self::assertSame(MediaPolicy::MAX_PER_LISTING, $photos->max);
    }

    public function testSecretValueNeverEntersTheSharedCache(): void
    {
        $settings = $this->settings(new SettingCatalog([
            new SettingDefinition('integration.token', SettingType::String, '', secret: true),
            new SettingDefinition('listing.expiry_days', SettingType::Int, '90', 7, 365),
        ]));
        $settings->set('integration.token', self::SECRET_VALUE, $this->actor);
        $settings->set('listing.expiry_days', '45', $this->actor);

        // Lectures (le cache se remplit) : le secret reste lisible par le code, mais pas dans cache.app.
        self::assertSame(self::SECRET_VALUE, $settings->get('integration.token'));
        self::assertSame(45, $settings->get('listing.expiry_days'));
        $described = $settings->describeAll();
        self::assertFalse($described[0]['isDefault']);
        self::assertNull($described[0]['display']);

        $item = self::getContainer()->get('cache.app')->getItem(Settings::CACHE_KEY);
        self::assertTrue($item->isHit(), 'Le cache doit etre rempli pour que ce test prouve quelque chose.');
        $cached = serialize($item->get());
        self::assertStringNotContainsString(self::SECRET_VALUE, $cached);
        self::assertStringNotContainsString('integration.token', $cached);
        self::assertStringContainsString('45', $cached);
    }

    public function testAnyReadFailureFallsBackToDefaultsAndIsLogged(): void
    {
        $this->connection->executeStatement("INSERT INTO setting (setting_key, value, updated_at) VALUES ('listing.expiry_days', '30', NOW())");
        $logger = new RecordingLogger();

        $settings = $this->settings(null, new ThrowingCache(), $logger);

        self::assertSame(90, $settings->get('listing.expiry_days'));
        self::assertGreaterThanOrEqual(1, $logger->countAt('error'), 'Un echec de lecture ne doit jamais etre silencieux.');
    }

    public function testConcurrentFirstInsertionDoesNotFailNorCloseTheEntityManager(): void
    {
        $this->connection->executeStatement("INSERT INTO setting (setting_key, value, updated_at) VALUES ('listing.expiry_days', '30', NOW())");
        $stale = new class($this->em) extends SettingRepository {
            private bool $first = true;

            public function find(string $key): ?Setting
            {
                if ($this->first) {
                    $this->first = false;

                    return null;
                }

                return parent::find($key);
            }
        };
        $settings = $this->settings(null, null, null, $stale);

        $settings->set('listing.expiry_days', '60', $this->actor);

        self::assertTrue($this->em->isOpen(), 'L\'EntityManager ne doit pas etre ferme.');
        self::assertSame('60', $this->connection->fetchOne("SELECT value FROM setting WHERE setting_key = 'listing.expiry_days'"));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM setting WHERE setting_key = 'listing.expiry_days'"));
        $context = json_decode((string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'admin.setting.changed' AND actor_id = :a", ['a' => $this->actor->toRfc4122()]), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame('30', $context['before'], 'L\'audit porte la valeur reelle avant la modification.');
        self::assertSame('60', $context['after']);
    }

    private function settings(?SettingCatalog $catalog = null, ?CacheInterface $cache = null, ?RecordingLogger $logger = null, ?SettingRepository $repository = null): Settings
    {
        return new Settings(
            $repository ?? new SettingRepository($this->em),
            $catalog ?? new SettingCatalog(),
            $cache ?? $this->cache,
            $this->em,
            self::getContainer()->get(AuditLogger::class),
            new NativeClock(),
            $logger ?? new RecordingLogger(),
        );
    }
}
