<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation\Support;

/**
 * Analyse minimale d'un message ICU (MessageFormat) : variables utilisees, blocs de pluriel avec leurs selecteurs,
 * erreurs de syntaxe evidentes. Sert a la parite stricte des variables entre fr / ar / en (une variable oubliee dans une
 * langue s'afficherait en clair ou serait perdue) et aux regles de pluriel de l'arabe (6 categories CLDR).
 *
 * Volontairement limite : arguments simples, `number`/`date`/`time`, `plural`, `selectordinal`, `select` (imbriques).
 */
final class IcuMessage
{
    /** @var array<string, string> nom => type ('' pour un argument simple) */
    private array $args = [];

    /** @var list<array{arg: string, type: string, selectors: list<string>}> */
    private array $branches = [];

    /** @var list<string> */
    private array $errors = [];

    private function __construct(private readonly string $source)
    {
    }

    public static function parse(string $message): self
    {
        $parsed = new self($message);
        $i = 0;
        $parsed->message($i, false);
        if ($i < \strlen($message)) {
            $parsed->errors[] = 'Accolade fermante en trop.';
        }

        return $parsed;
    }

    /**
     * @return list<string> noms d'arguments, tries
     */
    public function arguments(): array
    {
        $names = array_map('strval', array_keys($this->args));
        sort($names);

        return $names;
    }

    /**
     * @return list<string> arguments numeriques (plural, selectordinal, number) : a formater avec un entier
     */
    public function numericArguments(): array
    {
        $names = [];
        foreach ($this->args as $name => $type) {
            if (\in_array($type, ['plural', 'selectordinal', 'number'], true)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * @return list<array{arg: string, type: string, selectors: list<string>}>
     */
    public function branches(): array
    {
        return $this->branches;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    private function message(int &$i, bool $inBranch): void
    {
        $length = \strlen($this->source);
        while ($i < $length) {
            $char = $this->source[$i];
            if ('}' === $char) {
                if ($inBranch) {
                    return;
                }
                $this->errors[] = 'Accolade fermante en trop.';
                ++$i;

                continue;
            }
            if ("'" === $char && $i + 1 < $length && \in_array($this->source[$i + 1], ['{', '}'], true)) {
                $this->errors[] = 'Apostrophe ASCII devant une accolade : utilisez l’apostrophe typographique.';
            }
            if ('{' === $char) {
                ++$i;
                $this->argument($i);

                continue;
            }
            ++$i;
        }
        if ($inBranch) {
            $this->errors[] = 'Accolade non fermee.';
        }
    }

    private function argument(int &$i): void
    {
        $length = \strlen($this->source);
        $name = '';
        while ($i < $length && !\in_array($this->source[$i], [',', '}'], true)) {
            $name .= $this->source[$i++];
        }
        $name = trim($name);
        if ('' === $name || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            $this->errors[] = \sprintf('Nom d’argument invalide : "%s".', $name);
        }
        if ($i >= $length) {
            $this->errors[] = 'Argument non ferme.';

            return;
        }
        if ('}' === $this->source[$i]) {
            ++$i;
            $this->args[$name] ??= '';

            return;
        }
        ++$i; // ','
        $type = '';
        while ($i < $length && !\in_array($this->source[$i], [',', '}'], true)) {
            $type .= $this->source[$i++];
        }
        $type = trim($type);
        $this->args[$name] = $type;
        if ($i >= $length) {
            $this->errors[] = 'Argument non ferme.';

            return;
        }
        if ('}' === $this->source[$i]) {
            ++$i;

            return;
        }
        ++$i; // ','
        if (!\in_array($type, ['plural', 'selectordinal', 'select'], true)) {
            // style (number, date, time...) : on saute jusqu'a l'accolade fermante de l'argument.
            $depth = 0;
            while ($i < $length && !('}' === $this->source[$i] && 0 === $depth)) {
                if ('{' === $this->source[$i]) {
                    ++$depth;
                } elseif ('}' === $this->source[$i]) {
                    --$depth;
                }
                ++$i;
            }
            ++$i;

            return;
        }
        $selectors = [];
        while (true) {
            while ($i < $length && ctype_space($this->source[$i])) {
                ++$i;
            }
            if ($i >= $length) {
                $this->errors[] = 'Argument non ferme.';
                break;
            }
            if ('}' === $this->source[$i]) {
                ++$i;
                break;
            }
            $selector = '';
            while ($i < $length && '{' !== $this->source[$i] && !ctype_space($this->source[$i]) && '}' !== $this->source[$i]) {
                $selector .= $this->source[$i++];
            }
            while ($i < $length && ctype_space($this->source[$i])) {
                ++$i;
            }
            if ($i >= $length || '{' !== $this->source[$i] || '' === $selector) {
                $this->errors[] = \sprintf('Selecteur "%s" sans bloc.', $selector);
                break;
            }
            ++$i;
            $selectors[] = $selector;
            $this->message($i, true);
            ++$i; // '}' de la branche
        }
        $this->branches[] = ['arg' => $name, 'type' => $type, 'selectors' => $selectors];
        if (!\in_array('other', $selectors, true)) {
            $this->errors[] = \sprintf('L’argument "%s" (%s) n’a pas de branche "other".', $name, $type);
        }
    }
}
