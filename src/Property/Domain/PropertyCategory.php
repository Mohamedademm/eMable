<?php

declare(strict_types=1);

namespace App\Property\Domain;

enum PropertyCategory: string
{
    case Residential = 'residential';
    case Land = 'land';
    case Commercial = 'commercial';
    case Professional = 'professional';
}
