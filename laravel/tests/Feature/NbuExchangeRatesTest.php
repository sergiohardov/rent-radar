<?php

use App\Contracts\ExchangeRates;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use App\Services\Money\NbuExchangeRates;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The rates of 22 December 2026, three of the currencies the bank lists.
 *
 * @return list<array<string, mixed>>
 */
function nbuRates(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/nbu/exchange.json')), true);
}

it('keeps the rates of the National Bank', function () {
    Http::fake(['bank.gov.ua/*' => Http::response(nbuRates())]);

    $this->artisan('rates:refresh')
        ->expectsOutputToContain('1 USD = 45.2383 UAH')
        ->expectsOutputToContain('1 EUR = 48.3986 UAH')
        ->assertSuccessful();

    $rates = app(ExchangeRates::class);
    expect($rates)->toBeInstanceOf(NbuExchangeRates::class)
        ->and($rates->uahPer(Currency::Usd))->toBe(45.2383)
        ->and($rates->uahPer(Currency::Eur))->toBe(48.3986);
});

it('never goes to the bank to answer', function () {
    $rates = app(ExchangeRates::class);

    expect($rates->uahPer(Currency::Usd))->toBeNull()
        ->and($rates->uahPer(Currency::Uah))->toBe(1.0);
    Http::assertNothingSent();
});

it('keeps the previous rates when the bank fails', function (mixed $body, int $status) {
    Http::fakeSequence('bank.gov.ua/*')->push(nbuRates())->push($body, $status);
    $this->artisan('rates:refresh')->assertSuccessful();
    Log::spy();

    $this->artisan('rates:refresh')->assertFailed();

    expect(app(ExchangeRates::class)->uahPer(Currency::Usd))->toBe(45.2383);
    Log::shouldHaveReceived('error')->once();
})->with([
    'an error' => ['Service Unavailable', 503],
    'not JSON' => ['<html>Maintenance</html>', 200],
    'no rates' => [[], 200],
    'no euro' => [[['cc' => 'USD', 'rate' => 45.1]], 200],
    'a zero rate' => [[['cc' => 'USD', 'rate' => 0], ['cc' => 'EUR', 'rate' => 48.1]], 200],
]);

it('keeps the previous rates when the bank does not answer', function () {
    Http::fakeSequence('bank.gov.ua/*')->push(nbuRates())->pushFailedConnection();
    $this->artisan('rates:refresh')->assertSuccessful();

    $this->artisan('rates:refresh')->assertFailed();

    expect(app(ExchangeRates::class)->uahPer(Currency::Usd))->toBe(45.2383);
});

it('forgets the rates after seven days without the bank', function () {
    Http::fake(['bank.gov.ua/*' => Http::response(nbuRates())]);
    $this->artisan('rates:refresh')->assertSuccessful();

    $this->travel(6)->days();
    expect(app(ExchangeRates::class)->uahPer(Currency::Usd))->toBe(45.2383);

    $this->travel(2)->days();
    expect(app(ExchangeRates::class)->uahPer(Currency::Usd))->toBeNull();
});

it('is refreshed every hour', function () {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event) => str_contains((string) $event->command, 'rates:refresh'));

    expect($event->expression)->toBe('0 * * * *');
});

it('reads cache at most once per comparison pass, even when rates are missing', function () {
    config(['cache.stores.database.connection' => config('database.default')]);
    $rates = new NbuExchangeRates(app(HttpFactory::class), Cache::store('database'));
    app()->instance(ExchangeRates::class, $rates);
    $filter = app(FieldFilter::class);
    $search = (new Search(['price_max' => 18000]))->setRelation('places', new Collection);
    $listing = fn (Currency $currency, int $price) => new Listing(['currency' => $currency, 'price' => $price]);
    $pass = $filter->forPass();

    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($pass->check($search, $listing(Currency::Uah, 18000))->passes())->toBeTrue()
        ->and(DB::getQueryLog())->toBe([]);
    expect($pass->check($search, $listing(Currency::Usd, 400))->unknown)->toBe([Condition::Price])
        ->and($pass->check($search, $listing(Currency::Eur, 375))->unknown)->toBe([Condition::Price])
        ->and($pass->check($search, $listing(Currency::Usd, 390))->unknown)->toBe([Condition::Price]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toHaveCount(1)
        ->and($queries[0]['query'])->toContain('from `cache`');

    Http::fakeSequence('bank.gov.ua/*')
        ->push(nbuRates())
        ->push([['cc' => 'USD', 'rate' => 44], ['cc' => 'EUR', 'rate' => 50]]);
    $rates->refresh();
    $withRates = $filter->forPass();

    DB::enableQueryLog();
    DB::flushQueryLog();
    expect($withRates->check($search, $listing(Currency::Usd, 400))->failed)->toBe([Condition::Price])
        ->and($withRates->check($search, $listing(Currency::Usd, 390))->passes())->toBeTrue()
        ->and($withRates->check($search, $listing(Currency::Eur, 370))->passes())->toBeTrue()
        ->and($withRates->check($search, $listing(Currency::Eur, 375))->failed)->toBe([Condition::Price]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toHaveCount(1)
        ->and($queries[0]['query'])->toContain('from `cache`');

    $rates->refresh();
    expect($rates->uahPer(Currency::Usd))->toBe(44.0)
        ->and($filter->forPass()->check($search, $listing(Currency::Usd, 400))->passes())->toBeTrue()
        ->and($withRates->check($search, $listing(Currency::Usd, 400))->failed)->toBe([Condition::Price])
        ->and($pass->check($search, $listing(Currency::Usd, 400))->unknown)->toBe([Condition::Price]);
});
