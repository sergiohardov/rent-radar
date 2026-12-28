<?php

use App\Enums\SourceName;
use App\Models\City;
use App\Models\Listing;
use App\Models\Search;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// The bot reads the cards of a city again and again: 20 a minute for all the cities together

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    $this->city = City::factory()->create();
    $this->feed = $this->city->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12], 'interval_minutes' => 10]);
    Search::factory()->for($this->city)->create(['started_at' => now()]);

    // The site: what is in its list, and what is special about a card
    $this->list = [];
    $this->cards = [];
    $this->read = [];
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'searchEngine')) {
            return Http::response(['items' => $this->list, 'count' => count($this->list)]);
        }
        $this->read[] = $id = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));

        return Http::response(($this->cards[$id] ?? []) + [
            'realty_id' => $id, 'city_id' => 12, 'realty_type_id' => 2, 'advert_type_id' => 3,
            'price' => 15000, 'currency_type' => 'грн', 'publishing_date' => '2026-10-03 12:00:00',
        ]);
    });

    // A card read long ago, its time has come
    $this->overdue = fn (int $id, ?City $city = null) => Listing::factory()->for($city ?? $this->city)->create([
        'external_id' => (string) $id, 'status' => 'active', 'last_checked_at' => now()->subDays(3), 'next_check_at' => now()->subDays(2),
    ]);
    $this->poll = function (int $minutes = 1) {
        foreach (range(1, $minutes) as $minute) {
            $this->artisan('feeds:poll');
            $this->travel(1)->minutes();
        }
    };
});

it('does not spend its reads on a city nobody searches in', function () {
    $idle = City::factory()->create();
    $idle->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 10, 'state_id' => 10]]);
    foreach (range(1001, 1030) as $id) {
        ($this->overdue)($id, $idle);
    }
    $this->travel(1)->minutes();
    ($this->overdue)(11);
    $this->list = [11];

    ($this->poll)();

    expect($this->read)->toBe([11]);
});
