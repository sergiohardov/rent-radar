<?php

namespace App\Console\Commands;

use App\Enums\Currency;
use App\Services\Money\NbuExchangeRates;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * The scheduler runs it every hour, so prices in dollars and euros can be compared with a budget.
 */
class RefreshRates extends Command
{
    protected $signature = 'rates:refresh';

    protected $description = 'Read the exchange rates of the National Bank of Ukraine';

    public function handle(NbuExchangeRates $rates): int
    {
        try {
            $rates->refresh();
        } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
            // The scheduler throws the command output away, so the log keeps the trace
            $this->error("The rates stay as they were: {$e->getMessage()}");
            Log::error("Exchange rates are not refreshed: {$e->getMessage()}");

            return self::FAILURE;
        }

        foreach ([Currency::Usd, Currency::Eur] as $currency) {
            $this->info("1 {$currency->value} = {$rates->uahPer($currency)} UAH");
        }

        return self::SUCCESS;
    }
}
