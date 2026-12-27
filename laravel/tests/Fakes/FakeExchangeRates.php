<?php

namespace Tests\Fakes;

use App\Contracts\ExchangeRates;
use App\Enums\Currency;

/**
 * Round rates that are easy to count with. Null means the rate is not known.
 */
final class FakeExchangeRates implements ExchangeRates
{
    public function __construct(
        private readonly ?float $usd = 45.0,
        private readonly ?float $eur = 50.0,
    ) {}

    public function snapshot(): self
    {
        return $this; // The test rates are immutable.
    }

    public function uahPer(Currency $currency): ?float
    {
        return match ($currency) {
            Currency::Uah => 1.0,
            Currency::Usd => $this->usd,
            Currency::Eur => $this->eur,
        };
    }
}
