<?php

declare(strict_types=1);

namespace App\Controller\Seo;

/**
 * Encodage JSON-LD sur (L4-l). Le contenu saisi par les utilisateurs (titre, description, noms) peut contenir `</script>` : les quatre
 * options JSON_HEX_* remplacent < > & ' " par leurs sequences \uXXXX, de sorte qu'aucune de ces valeurs ne puisse fermer la balise ni
 * ouvrir un attribut. Le resultat reste du JSON valide (json_decode le relit a l'identique). Une valeur absente est OMISE (jamais `null`,
 * jamais une chaine vide, jamais « undefined »).
 */
final class SeoJsonLd
{
    private const FLAGS = \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encode(array $data): string
    {
        return json_encode(self::prune($data), self::FLAGS);
    }

    /**
     * Retire recursivement null, chaines vides et tableaux vides (une liste vide ou un objet vide n'apporte rien au robot).
     */
    public static function prune(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $pruned = [];
        foreach ($value as $key => $item) {
            $item = self::prune($item);
            if (null === $item || '' === $item || [] === $item) {
                continue;
            }
            $pruned[$key] = $item;
        }

        return array_is_list($value) ? array_values($pruned) : $pruned;
    }
}
