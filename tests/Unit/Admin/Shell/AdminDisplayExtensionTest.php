<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Shell;

use App\Admin\Shell\Infrastructure\Twig\AdminDisplayExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * Valeurs techniques du back-office rendues lisibles : cles construites par prefixe, repli sur le code (jamais sur le nom
 * de la cle), durees « h min », surface avec unite, dates localisees.
 */
final class AdminDisplayExtensionTest extends TestCase
{
    private function extension(string $locale = 'fr'): AdminDisplayExtension
    {
        $translator = new Translator($locale);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'admin.role.moderator' => 'Moderateur',
            'audit.event.admin.user.suspended' => 'Compte suspendu',
            'admin.duration.under_minute' => 'moins d\'1 min',
            'admin.duration.minutes' => '{minutes} min',
            'admin.duration.hours' => '{hours} h',
            'admin.duration.hours_minutes' => '{hours} h {minutes} min',
            'admin.unit.area' => '{area, number} m²',
        ], $locale, 'messages+intl-icu');

        $stack = new RequestStack();
        $request = new Request();
        $request->setLocale($locale);
        $stack->push($request);

        return new AdminDisplayExtension($translator, $stack);
    }

    public function testRoleAndEventUseTheKeyPrefixAndFallBackToTheCode(): void
    {
        $ext = $this->extension();

        self::assertSame('Moderateur', $ext->role('ROLE_MODERATOR'));
        self::assertSame('ROLE_FUTURE_ROLE', $ext->role('ROLE_FUTURE_ROLE'), 'role sans libelle : le code, jamais admin.role.*');
        self::assertSame('Compte suspendu', $ext->event('admin.user.suspended'));
        self::assertSame('admin.user.unknown', $ext->event('admin.user.unknown'));
    }

    /**
     * @return iterable<string, array{int|float|string|null, string}>
     */
    public static function durations(): iterable
    {
        yield 'null' => [null, ''];
        yield 'invalid' => ['abc', ''];
        yield 'negative' => [-5, ''];
        yield 'seconds' => [20, 'moins d\'1 min'];
        yield 'one minute' => [60, '1 min'];
        yield 'minutes' => [45 * 60, '45 min'];
        yield 'round hours' => [2 * 3600, '2 h'];
        yield 'hours and minutes' => [3600 + 5 * 60, '1 h 5 min'];
        yield 'rounded to the minute' => [3600 + 5 * 60 + 40, '1 h 6 min'];
        yield 'more than a day' => [50 * 3600 + 12 * 60, '50 h 12 min'];
        yield 'float' => [90.0, '2 min'];
        yield 'numeric string (SQL percentile)' => ['5400', '1 h 30 min'];
    }

    #[DataProvider('durations')]
    public function testDurationIsReadable(int|float|string|null $seconds, string $expected): void
    {
        self::assertSame($expected, $this->extension()->duration($seconds));
    }

    public function testAreaCarriesItsUnit(): void
    {
        self::assertSame('90 m²', $this->extension()->area(90));
        self::assertSame('', $this->extension()->area(null));
    }

    public function testDatesAreLocalisedAndNeverARawTimestamp(): void
    {
        $date = new \DateTimeImmutable('2026-12-14 09:05:07', new \DateTimeZone('UTC'));

        $fr = $this->extension('fr')->datetime($date);
        $en = $this->extension('en')->datetime($date);

        self::assertNotSame($fr, $en, 'le format suit la langue de la requete');
        self::assertStringContainsString('14', $fr);
        self::assertStringNotContainsString('2026-12-14 09:05', $fr);
        self::assertStringContainsString('07', $this->extension('en')->datetime($date, true), 'avec secondes');
        self::assertStringNotContainsString('07', $en, 'sans secondes par defaut');
        // Chaine SQL (colonne timestamptz) acceptee ; valeur illisible rendue telle quelle, sans exception.
        self::assertNotSame('2026-12-14 09:05:07+00', $this->extension()->datetime('2026-12-14 09:05:07+00'));
        self::assertSame('pas une date', $this->extension()->datetime('pas une date'));
        self::assertSame('', $this->extension()->datetime(null));
    }
}
