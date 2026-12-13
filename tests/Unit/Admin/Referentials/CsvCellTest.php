<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Referentials;

use App\Admin\Referentials\Application\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * L3-h : injection de formules (CSV injection). Tout texte qui peut etre interprete comme une formule par un tableur
 * ressort precede d'une apostrophe ; le reste est inchange.
 */
final class CsvCellTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cells(): iterable
    {
        yield 'egal' => ["=cmd|' /C calc'!A0", "'=cmd|' /C calc'!A0"];
        yield 'plus' => ['+1+1', "'+1+1"];
        yield 'moins' => ['-2+3', "'-2+3"];
        yield 'arobase' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'tabulation' => ["\t=1", "'\t=1"];
        yield 'retour chariot' => ["\r=1", "'\r=1"];
        yield 'espaces puis formule' => ['  =1+1', "'  =1+1"];
        yield 'formule HYPERLINK' => ['=HYPERLINK("http://evil.example","x")', "'=HYPERLINK(\"http://evil.example\",\"x\")"];
        yield 'texte ordinaire' => ['La Marsa', 'La Marsa'];
        yield 'arabe' => ['المرسى', 'المرسى'];
        yield 'vide' => ['', ''];
        yield 'signe au milieu' => ['a=b', 'a=b'];
        yield 'chiffre' => ['2026', '2026'];
    }

    #[DataProvider('cells')]
    public function testFormulaTriggersAreNeutralised(string $input, string $expected): void
    {
        self::assertSame($expected, CsvCell::safe($input));
    }
}
