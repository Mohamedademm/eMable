<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * Erreur metier : porte un code stable (cle de traduction) et des parametres
 * sans donnee sensible. L'interface traduit le code ; le message reste technique.
 */
abstract class DomainError extends \DomainException
{
    /**
     * @param array<string, scalar> $parameters
     */
    public function __construct(
        private readonly string $errorCode,
        string $message = '',
        private readonly array $parameters = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct('' !== $message ? $message : $errorCode, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, scalar>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }
}
