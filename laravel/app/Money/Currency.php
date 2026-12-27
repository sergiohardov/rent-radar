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

    /** The way people write it after an amount */
    public function sign(): string
    {
        return match ($this) {
            self::Uah => 'грн',
            self::Usd => '$',
            self::Eur => '€',
        };
    }
}
