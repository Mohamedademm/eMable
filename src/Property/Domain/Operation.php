<?php

declare(strict_types=1);

namespace App\Property\Domain;

/**
 * Operation portee par une annonce (un bien peut avoir une annonce de vente ET une de location).
 */
enum Operation: string
{
    case Sale = 'sale';
    case Rent = 'rent';
}
