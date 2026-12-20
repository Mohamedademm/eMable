<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonction Twig `seo_head(page_meta)` (L4-l) : renvoie la tete SEO (SeoHead) de la page courante, ou null. Appelee UNE fois, par
 * templates/base.html.twig ; les gabarits des pages n'ont rien a faire (le contexte leur donne deja criteria, listing, agency, city...).
 * Le calcul est dans SeoHeadBuilder, charge a la demande (extension d'execution : aucun service n'est instancie pour une page sans SEO).
 */
final class SeoHeadExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('seo_head', [SeoHeadBuilder::class, 'head'], ['needs_context' => true])];
    }
}
