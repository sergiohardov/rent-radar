<?php

use App\Contracts\ExchangeRates;
use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Services\Money\NbuExchangeRates;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeExchangeRates;

/**
 * A saved two-room flat for 12 000 hryvnias, with the given fields changed.
 *
 * @param  array<string, mixed>  $fields
 */
function savedFlat(City $city, string $id, array $fields = []): Listing
{
    return Listing::create($fields + [
        'source' => SourceName::DimRia,
        'external_id' => $id,
        'city_id' => $city->id,
        'url' => "https://example.test/{$id}",
        'price' => 12000,
        'currency' => Currency::Uah,
        'rooms' => 2,
        'floor' => 5,
        'floors_total' => 9,
        'area' => 50,
        'photo_urls' => [],
        'raw' => [],
    ]);
}

beforeEach(function () {
    $this->city = City::factory()->create(['name' => 'Одеса']);
    $this->search = Search::factory()->for($this->city)->create(['price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2, 'floor_max' => 10]);
});

it('shows what suits the search and why the rest does not', function () {
    savedFlat($this->city, 'suits');
    savedFlat($this->city, 'in-dollars', ['price' => 400, 'currency' => Currency::Usd]);
    savedFlat($this->city, 'too-much', ['price' => 20000, 'rooms' => 3]);
    savedFlat($this->city, 'euro', ['rooms' => 1, 'floor' => null, 'description' => 'Здам євродвушку']);

    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('Одеса: price up to 15 000 UAH, rooms 2, floor up to 10')
        ->expectsOutputToContain('Suits: 3 of 4')
        ->expectsTable(['Price', 'Rooms', 'Floor', 'Area', 'Notes', 'Link'], [
            ['12 000 UAH', '1', '?/9', '50 m²', 'euro two-room, floor unknown', 'https://example.test/euro'],
            ['400 USD', '2', '5/9', '50 m²', 'price unknown', 'https://example.test/in-dollars'],
            ['12 000 UAH', '2', '5/9', '50 m²', '', 'https://example.test/suits'],
        ])
        ->expectsOutputToContain('Rejected: 1 of 4')
        ->expectsTable(['Price', 'Rooms', 'Floor', 'Area', 'Rejected by', 'Link'], [
            ['20 000 UAH', '3', '5/9', '50 m²', 'price, rooms', 'https://example.test/too-much'],
        ])
        ->assertSuccessful();
});

it('compares a price in dollars once there is a rate', function () {
    app()->instance(ExchangeRates::class, new FakeExchangeRates(usd: 45.0));
    savedFlat($this->city, 'in-dollars', ['price' => 400, 'currency' => Currency::Usd]);

    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('Suits: 0 of 1')
        ->expectsOutputToContain('Rejected: 1 of 1')
        ->assertSuccessful();
});

it('reads rates once for an entire preview and again for the next one', function () {
    config(['cache.stores.database.connection' => config('database.default')]);
    $rates = new NbuExchangeRates(app(HttpFactory::class), Cache::store('database'));
    app()->instance(ExchangeRates::class, $rates);
    Http::fakeSequence('bank.gov.ua/*')
        ->push([['cc' => 'USD', 'rate' => 45], ['cc' => 'EUR', 'rate' => 48]])
        ->push([['cc' => 'USD', 'rate' => 35], ['cc' => 'EUR', 'rate' => 55]]);
    $rates->refresh();
    savedFlat($this->city, 'in-dollars-1', ['price' => 400, 'currency' => Currency::Usd]);
    savedFlat($this->city, 'in-dollars-2', ['price' => 400, 'currency' => Currency::Usd]);
    savedFlat($this->city, 'in-euros', ['price' => 300, 'currency' => Currency::Eur]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('Suits: 1 of 3')
        ->expectsOutputToContain('Rejected: 2 of 3')
        ->assertSuccessful();
    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from `cache`'));
    DB::disableQueryLog();
    expect($reads)->toHaveCount(1);

    $rates->refresh();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('Suits: 2 of 3')
        ->expectsOutputToContain('Rejected: 1 of 3')
        ->assertSuccessful();
    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from `cache`'));
    DB::disableQueryLog();
    expect($reads)->toHaveCount(1);
});

it('checks the required wishes by the saved answers', function () {
    $cat = Criterion::factory()->create();
    SearchCriterion::factory()->for($cat)->create(['search_id' => $this->search->id, 'required' => true]);
    $answers = ['no-cats' => [Answer::No, 'без тварин'], 'cats' => [Answer::Yes, 'можна з тваринами']];
    foreach ($answers as $id => [$answer, $quote]) {
        ListingAnswer::factory()->create(['listing_id' => savedFlat($this->city, $id)->id, 'criterion_id' => $cat->id, 'answer' => $answer, 'quote' => $quote]);
    }
    savedFlat($this->city, 'not-asked');

    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('floor up to 10, required: Можна з котом')
        ->expectsTable(['Price', 'Rooms', 'Floor', 'Area', 'Notes', 'Link'], [
            ['12 000 UAH', '2', '5/9', '50 m²', 'wishes not checked', 'https://example.test/not-asked'],
            ['12 000 UAH', '2', '5/9', '50 m²', '', 'https://example.test/cats'],
        ])
        ->expectsTable(['Price', 'Rooms', 'Floor', 'Area', 'Rejected by', 'Link'], [
            ['12 000 UAH', '2', '5/9', '50 m²', 'Можна з котом: «без тварин»', 'https://example.test/no-cats'],
        ])
        ->assertSuccessful();
});

it('looks only at the city of the search', function () {
    savedFlat(City::factory()->create(), 'elsewhere');

    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain('No saved listings in this city yet.')
        ->assertSuccessful();
});

it('checks the newest listings up to the limit', function () {
    savedFlat($this->city, 'older');
    savedFlat($this->city, 'newer');

    $this->artisan('searches:preview', ['search' => $this->search->id, '--limit' => 1])
        ->expectsOutputToContain('Suits: 1 of 1')
        ->expectsOutputToContain('https://example.test/newer')
        ->doesntExpectOutputToContain('https://example.test/older')
        ->assertSuccessful();
});

it('describes every kind of limit', function (array $conditions, string $description) {
    $this->search->update(['price_max' => null, 'rooms_min' => null, 'rooms_max' => null, 'floor_max' => null, ...$conditions]);

    $this->artisan('searches:preview', ['search' => $this->search->id])
        ->expectsOutputToContain($description)
        ->assertSuccessful();
})->with([
    'none' => [[], 'Одеса: no conditions'],
    'budget in dollars' => [['price_max' => 400, 'price_currency' => Currency::Usd], 'Одеса: price up to 400 USD'],
    'from' => [['rooms_min' => 2], 'Одеса: rooms from 2'],
    'between' => [['area_min' => 40, 'area_max' => 60], 'Одеса: area 40-60'],
    'no euro two-room' => [['rooms_min' => 2, 'euro_two_room' => EuroTwoRoomChoice::Reject], 'Одеса: rooms from 2, no euro two-room'],
    'last floor' => [['not_last_floor' => true], 'Одеса: not last floor'],
]);

it('says when there is no such search', function () {
    $this->artisan('searches:preview', ['search' => 999])
        ->expectsOutputToContain('No search with id 999')
        ->assertFailed();
});
