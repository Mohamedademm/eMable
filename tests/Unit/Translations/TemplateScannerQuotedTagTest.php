<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translations;

use App\Tests\Unit\Translation\Support\TemplateText;
use PHPUnit\Framework\TestCase;

/**
 * Lot 4.D : une action Stimulus ("keydown->public-gallery#key") contient un ">" DANS un attribut entre guillemets ; le
 * controle de texte en dur ne doit pas prendre ce nom de controleur pour du texte visible, ni manquer un vrai texte en dur.
 */
final class TemplateScannerQuotedTagTest extends TestCase
{
    public function testAnArrowInsideAQuotedAttributeIsNotVisibleText(): void
    {
        $twig = '<div data-controller="public-gallery" data-action="keydown->public-gallery#key"><a href="{{ url }}" data-action="click->public-gallery#select">{{ \'public.gallery.next\'|trans }}</a></div>';

        self::assertSame([], TemplateText::hardcodedText($twig));
    }

    public function testRealHardcodedTextNextToSuchAnAttributeIsStillReported(): void
    {
        $twig = '<a href="{{ url }}" data-action="click->public-gallery#select" title="Suivant">Page suivante</a>';

        $problems = TemplateText::hardcodedText($twig);

        self::assertContains('texte "Page suivante"', $problems);
        self::assertContains('attribut title="Suivant"', $problems);
    }

    public function testInlineStyleAfterAQuotedArrowIsStillReported(): void
    {
        $twig = '<div data-action="keydown->x#y" style="color:red"></div>';

        self::assertNotSame([], TemplateText::inlineCode($twig));
    }
}
