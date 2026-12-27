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

    /** @var array<string, float>|null */
    private ?array $snapshotRates = null;

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly bool $forPass = false,
    ) {}

    public function snapshot(): ExchangeRates
    {
        // The normal service stays live, even when a queue worker holds it between jobs.
        return new self($this->http, $this->cache, forPass: true);
    }

    public function uahPer(Currency $currency): ?float
    {
        if ($currency === Currency::Uah) {
            return 1.0;
        }

        return $this->rates()[$currency->value] ?? null;
    }

    /** @return array<string, float> */
    private function rates(): array
    {
        if (! $this->forPass) {
            return $this->cache->get(self::CACHE_KEY) ?? [];
        }

        // An empty array remembers a cache miss too, until the next pass.
        return $this->snapshotRates ??= $this->cache->get(self::CACHE_KEY) ?? [];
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
        $this->snapshotRates = null;
    }
}
