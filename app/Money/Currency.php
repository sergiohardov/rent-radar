<?php

namespace App\Money;

/**
 * Currencies listing prices come in. A price is an integer amount plus one of these.
 */
enum Currency: string
{
    case Uah = 'UAH';
    case Usd = 'USD';
    case Eur = 'EUR';
}
