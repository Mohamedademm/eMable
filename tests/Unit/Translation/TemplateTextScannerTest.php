<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use App\Tests\Unit\Translation\Support\TemplateText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le controle "pas de texte en dur" (AdminTemplatesNoHardcodedTextTest) ne vaut que si le detecteur detecte : ces cas fixent
 * ce qu'il doit refuser (rouge sans lui) et ce qu'il doit laisser passer (pas de faux positif sur les gabarits reels).
 */
final class TemplateTextScannerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function hardcodedProvider(): iterable
    {
        yield 'texte francais dans une balise' => ['<h1>Tableau de bord</h1>'];
        yield 'texte arabe' => ['<p>لوحة المؤشرات</p>'];
        yield 'texte anglais apres un echappement Twig' => ['<p>{{ count }} Users</p>'];
        yield 'bouton' => ['<button type="submit">Enregistrer</button>'];
        yield 'entite accentuee' => ['<p>Mod&eacute;ration</p>'];
        yield 'attribut aria-label' => ['<nav aria-label="Navigation principale"></nav>'];
        yield 'attribut title' => ['<a href="#" title="Fermer">x</a>'];
        yield 'attribut alt' => ['<img src="{{ url }}" alt="Photo principale">'];
        yield 'placeholder en prose' => ['<input placeholder="Rechercher un compte">'];
        yield 'litteral Twig phrase accentuee' => ["{{ x ?: 'Aucune donnée' }}"];
        yield 'litteral Twig phrase avec majuscule' => ["{{ x|default('Non disponible') }}"];
        yield 'texte dans un bloc if' => ['{% if a %}<span>Actif</span>{% endif %}'];
    }

    #[DataProvider('hardcodedProvider')]
    public function testHardcodedTextIsReported(string $twig): void
    {
        self::assertNotSame([], TemplateText::hardcodedText($twig), $twig);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cleanProvider(): iterable
    {
        yield 'cle de traduction' => ["<h1>{{ 'admin.dashboard.title'|trans }}</h1>"];
        yield 'attribut traduit' => ['<nav aria-label="{{ \'admin.nav.label\'|trans }}"></nav>'];
        yield 'commentaire Twig en francais' => ["{# Gabarit du back-office, texte libre ici #}\n<p>{{ 'a.b'|trans }}</p>"];
        yield 'entites de ponctuation' => ['<p>{{ a }} &middot; {{ b }} <span aria-hidden="true">&rarr;</span></p>'];
        yield 'marque' => ['<title>{{ t }} · eMable</title>'];
        yield 'identifiant technique' => ['<th>region_code</th>'];
        yield 'reference d\'exemple' => ['<input placeholder="EM-2026-000001">'];
        yield 'classes et formats dans Twig' => ["{{ d|date('Y-m-d H:i') }}<div class=\"{{ a ? 'badge badge--info' : 'badge' }}\"></div>"];
        yield 'accolades imbriquees' => ["{{ include('x.html.twig', {a: {b: 1}}) }}<p>{{ 'k.v'|trans }}</p>"];
        yield 'texte seulement numerique' => ['<li>{{ page }} / {{ pages }}</li>'];
        yield 'script externe' => ['<script src="{{ asset(\'a.js\') }}"></script>'];
    }

    #[DataProvider('cleanProvider')]
    public function testCleanTemplatesAreAccepted(string $twig): void
    {
        self::assertSame([], TemplateText::hardcodedText($twig), $twig);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inlineProvider(): iterable
    {
        yield 'attribut style' => ['<p style="color:red">x</p>'];
        yield 'balise style' => ['<style>p{color:red}</style>'];
        yield 'script en ligne' => ['<script>alert(1)</script>'];
        yield 'gestionnaire onclick' => ['<button onclick="go()">x</button>'];
        yield 'URL javascript' => ['<a href="javascript:void(0)">x</a>'];
    }

    #[DataProvider('inlineProvider')]
    public function testInlineStyleAndScriptAreReported(string $twig): void
    {
        self::assertNotSame([], TemplateText::inlineCode($twig), $twig);
    }

    public function testExternalScriptAndPlainMarkupAreNotInline(): void
    {
        self::assertSame([], TemplateText::inlineCode('<script src="/a.js" defer></script><p class="x" data-controller="y">z</p>'));
    }
}
