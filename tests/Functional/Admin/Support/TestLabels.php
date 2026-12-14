<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Support;

use Symfony\Component\Translation\Translator;

/**
 * Libelles DE TEST (ajoutes apres les fichiers de traduction, donc prioritaires) : les tests d'affichage ne dependent pas
 * du texte final redige par Design, seulement de la CONSTRUCTION des cles (admin.role.<role>, audit.event.<code>...).
 */
trait TestLabels
{
    /**
     * @param array<string, string> $messages cle => message ICU
     */
    protected function addTestLabels(array $messages, string $locale = 'fr'): void
    {
        $translator = static::getContainer()->get('translator.default');
        self::assertInstanceOf(Translator::class, $translator);
        // Le catalogue de la langue est mis en cache sur disque : on complete l'instance chargee en memoire (un addResource serait ignore).
        $translator->getCatalogue($locale)->add($messages, 'messages+intl-icu');
    }
}
