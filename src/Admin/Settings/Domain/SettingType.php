<?php

declare(strict_types=1);

namespace App\Admin\Settings\Domain;

enum SettingType: string
{
    case String = 'string';
    case Int = 'int';
    case Bool = 'bool';
    case Email = 'email';
    case Enum = 'enum';
}
