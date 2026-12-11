<?php

declare(strict_types=1);

namespace App\Property\Domain;

/**
 * Mode de prix explicite (cahier §6) : une annonce gratuite ou "sur demande" est configuree
 * explicitement, jamais deduite d'un montant nul ou absent.
 */
enum PriceMode: string
{
    case Fixed = 'fixed';
    case OnRequest = 'on_request';
    case Free = 'free';
}
