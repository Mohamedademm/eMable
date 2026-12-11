<?php

declare(strict_types=1);

namespace App\Property\Domain;

enum RentPeriod: string
{
    case Day = 'day';
    case Month = 'month';
    case Year = 'year';
}
