<?php

namespace App\Contracts;

use App\Enums\Currency;

/**
 * How much currencies cost in hryvnias.
 */
interface ExchangeRates
{
    /**
     * @return float|null hryvnias for one unit of the currency, null when the rate is not known
     */
    public function uahPer(Currency $currency): ?float;

    /** Rates for one comparison pass, read when first needed. */
    public function snapshot(): self;
}
