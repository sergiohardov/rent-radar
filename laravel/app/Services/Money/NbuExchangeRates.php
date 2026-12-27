<?php

namespace App\Services\Money;

use App\Contracts\ExchangeRates;
use App\Enums\Currency;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;
use UnexpectedValueException;

/**
 * Official rates of the National Bank of Ukraine. Reading the site and giving a
 * rate are apart: refresh() runs on a schedule, uahPer() never waits for the network.
 */
final class NbuExchangeRates implements ExchangeRates
{
    private const URL = 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?json';

    private const CACHE_KEY = 'money.nbu-rates';

    /** While the bank does not answer, the last rates serve this long: a budget does not need today's exact rate */
    private const KEEP_DAYS = 7;

    private const TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
    ) {}

    public function uahPer(Currency $currency): ?float
    {
        if ($currency === Currency::Uah) {
            return 1.0;
        }

        return $this->cache->get(self::CACHE_KEY)[$currency->value] ?? null;
    }

    /**
     * Reads today's rates. If it fails, the previous ones stay.
     *
     * @throws ConnectionException|RequestException|UnexpectedValueException
     */
    public function refresh(): void
    {
        $response = $this->http->timeout(self::TIMEOUT_SECONDS)->acceptJson()->get(self::URL)->throw();
        $published = array_column((array) $response->json(), 'rate', 'cc');

        $rates = [];
        foreach ([Currency::Usd, Currency::Eur] as $currency) {
            $rate = $published[$currency->value] ?? null;
            if (! is_numeric($rate) || $rate <= 0) {
                throw new UnexpectedValueException("The National Bank gave no rate for {$currency->value}");
            }

            $rates[$currency->value] = (float) $rate;
        }

        $this->cache->put(self::CACHE_KEY, $rates, now()->addDays(self::KEEP_DAYS));
    }
}
