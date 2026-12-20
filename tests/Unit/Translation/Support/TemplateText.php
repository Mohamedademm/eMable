<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation\Support;

/**
 * Analyse statique d'un gabarit Twig : texte visible ecrit en dur (hors cle de traduction) et style / script en ligne.
 *
 * Heuristique assumee et documentee :
 *  - texte visible = ce qui reste d'un gabarit une fois retires les commentaires, les balises Twig, les balises HTML et les
 *    entites (&middot;, &rarr;...) : s'il y reste une lettre (latine, accentuee ou arabe), c'est un texte en dur ;
 *  - exemptions : le nom de marque (eMable) et les identifiants techniques (region_code, EM-2026-000001, CSV) ;
 *  - attributs lus par les lecteurs d'ecran ou affiches (alt, title, aria-label, placeholder...) : meme regle ;
 *  - litteraux entre guillemets DANS une expression Twig : refuses s'ils ressemblent a une phrase (lettre non ASCII, ou
 *    espace + majuscule initiale + mot en minuscules, ex. 'Fermer la fenetre') ; les cles, classes CSS et formats de date passent.
 */
final class TemplateText
{
    private const MARK = "\u{E000}";

    private const TEXT_ATTRIBUTES = ['alt', 'title', 'aria-label', 'aria-description', 'aria-roledescription', 'aria-valuetext', 'placeholder', 'label'];

    /**
     * @return list<string> descriptions des textes en dur trouves (vide = gabarit propre)
     */
    public static function hardcodedText(string $twig): array
    {
        [$html, $problems] = self::stripTwig(self::withoutComments($twig));

        // Attributs de texte (avant retrait des balises).
        if (preg_match_all('/<[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                foreach (self::TEXT_ATTRIBUTES as $attribute) {
                    if (preg_match('/\s'.preg_quote($attribute, '/').'\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m)) {
                        $value = self::withoutExemptTokens(self::visible($m[1].($m[2] ?? '')));
                        if (1 === preg_match('/\p{L}/u', $value)) {
                            $problems[] = \sprintf('attribut %s="%s"', $attribute, trim($value));
                        }
                    }
                }
            }
        }

        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = preg_replace('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', ' ', $text) ?? $text;
        $text = self::withoutExemptTokens(self::visible($text));
        if (preg_match_all('/\p{L}[\p{L}\p{M}\p{N}\'’ .,:;!?()\/-]*/u', $text, $words)) {
            foreach ($words[0] as $word) {
                $problems[] = \sprintf('texte "%s"', trim($word));
            }
        }

        return $problems;
    }

    /**
     * Style ou script en ligne (CSP stricte) : <style>, <script> sans src, attribut style, gestionnaire on*, URL javascript:.
     *
     * @return list<string>
     */
    public static function inlineCode(string $twig): array
    {
        [$html] = self::stripTwig(self::withoutComments($twig));
        $problems = [];
        if (1 === preg_match('/<style\b/i', $html)) {
            $problems[] = 'balise <style>';
        }
        if (preg_match_all('/<script\b[^>]*>/i', $html, $scripts)) {
            foreach ($scripts[0] as $script) {
                if (1 !== preg_match('/\ssrc\s*=/i', $script)) {
                    $problems[] = 'balise <script> sans src';
                }
            }
        }
        if (preg_match_all('/<[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (1 === preg_match('/\sstyle\s*=/i', $tag)) {
                    $problems[] = 'attribut style : '.trim(substr($tag, 0, 60));
                }
                if (1 === preg_match('/\son[a-z]+\s*=/i', $tag)) {
                    $problems[] = 'gestionnaire d’evenement en ligne : '.trim(substr($tag, 0, 60));
                }
                if (1 === preg_match('/(?:href|src|action|formaction)\s*=\s*["\']\s*javascript:/i', $tag)) {
                    $problems[] = 'URL javascript: : '.trim(substr($tag, 0, 60));
                }
            }
        }

        return $problems;
    }

    /**
     * Litteraux entre guillemets d'un gabarit, dans les balises {{ }} et {% %} uniquement.
     *
     * @return list<string>
     */
    public static function twigLiterals(string $twig): array
    {
        $literals = [];
        foreach (self::twigBlocks(self::withoutComments($twig)) as [, , $block]) {
            foreach (self::literals($block) as $literal) {
                $literals[] = $literal;
            }
        }

        return $literals;
    }

    private static function withoutComments(string $twig): string
    {
        return preg_replace('/\{#.*?#\}/s', '', $twig) ?? $twig;
    }

    /**
     * Remplace chaque balise Twig par un marqueur et signale les litteraux qui ressemblent a une phrase.
     *
     * @return array{0: string, 1: list<string>} gabarit sans Twig, problemes
     */
    private static function stripTwig(string $source): array
    {
        $problems = [];
        $out = '';
        $offset = 0;
        foreach (self::twigBlocks($source) as [$start, $end, $block]) {
            $out .= substr($source, $offset, $start - $offset).self::MARK;
            $offset = $end;
            foreach (self::literals($block) as $literal) {
                if (self::looksLikeSentence($literal)) {
                    $problems[] = \sprintf('litteral Twig "%s"', $literal);
                }
            }
        }

        return [$out.substr($source, $offset), $problems];
    }

    /**
     * Balises {{ ... }} et {% ... %} (guillemets et accolades imbriquees comprises).
     *
     * @return list<array{0: int, 1: int, 2: string}> debut, fin et texte de chaque balise
     */
    private static function twigBlocks(string $source): array
    {
        $blocks = [];
        $length = \strlen($source);
        $i = 0;
        while ($i < $length - 1) {
            $open = $source[$i].$source[$i + 1];
            if ('{{' !== $open && '{%' !== $open) {
                ++$i;

                continue;
            }
            $start = $i;
            $closer = '{{' === $open ? '}}' : '%}';
            $j = $i + 2;
            $quote = null;
            $depth = 0;
            while ($j < $length) {
                $c = $source[$j];
                if (null !== $quote) {
                    if ('\\' === $c) {
                        ++$j;
                    } elseif ($c === $quote) {
                        $quote = null;
                    }
                } elseif ('"' === $c || "'" === $c) {
                    $quote = $c;
                } elseif ('{' === $c) {
                    ++$depth;
                } elseif ('}' === $c && $depth > 0 && '{{' === $open) {
                    --$depth;
                } elseif ($j + 1 < $length && $source[$j].$source[$j + 1] === $closer && (0 === $depth || '%}' === $closer)) {
                    break;
                }
                ++$j;
            }
            $end = min($length, $j + 2);
            $blocks[] = [$start, $end, substr($source, $start, $end - $start)];
            $i = $end;
        }

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private static function literals(string $block): array
    {
        $literals = [];
        if (preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $block, $m, \PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $single = $match[1] ?? '';
                $literals[] = '' !== $single ? $single : ($match[2] ?? '');
            }
        }

        return array_values(array_filter($literals, static fn (string $l): bool => '' !== $l));
    }

    private static function looksLikeSentence(string $literal): bool
    {
        if (1 === preg_match('/[^\x00-\x7F]/u', $literal) && 1 === preg_match('/\p{L}/u', $literal)) {
            return true; // lettre accentuee ou arabe : jamais une cle ni une classe CSS
        }

        return str_contains($literal, ' ') && 1 === preg_match('/^\p{Lu}/u', $literal) && 1 === preg_match('/\p{Ll}{3,}/u', $literal);
    }

    /**
     * Retire ce qui n'est pas du texte a traduire : le nom de marque et les identifiants techniques (region_code, EM-2026-000001, CSV).
     */
    private static function withoutExemptTokens(string $text): string
    {
        return preg_replace_callback('/\S+/u', static function (array $m): string {
            $token = trim($m[0], " \t\n\r.,:;!?()[]\"'’«»·");
            if ('' === $token || 'eMable' === $token) {
                return ' ';
            }
            $identifier = 1 === preg_match('/^[A-Za-z0-9]+(?:[_-][A-Za-z0-9]+)*$/', $token) && (str_contains($token, '_') || 1 !== preg_match('/[a-z]/', $token));

            return $identifier ? ' ' : $m[0];
        }, $text) ?? $text;
    }

    private static function visible(string $fragment): string
    {
        $fragment = str_replace(self::MARK, ' ', $fragment);

        return html_entity_decode($fragment, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
