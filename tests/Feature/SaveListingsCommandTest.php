<?php

use App\Models\City;
use App\Models\Listing;
use Database\Seeders\CitySeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(CitySeeder::class);
});

it('saves fresh listings of a city from each of its sites', function () {
    fakeDimRia();

    $this->artisan('listings:fetch Одеса')
        ->expectsOutputToContain('dimria: 3 read, 3 new, 0 already saved')
        ->assertSuccessful();

    expect(Listing::pluck('external_id')->sort()->values()->all())->toBe(['34998875', '34998903', '34999109'])
        ->and(Listing::where('city_id', City::sole()->id)->count())->toBe(3);

    // the city as the feed names it on the site
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'searchEngine')
        && $request['state_id'] === 12
        && $request['city_id'] === 12);
});

it('does not save a listing twice', function () {
    fakeDimRia();

    $this->artisan('listings:fetch Одеса')->assertSuccessful();
    $this->artisan('listings:fetch Одеса')
        ->expectsOutputToContain('dimria: 3 read, 0 new, 3 already saved')
        ->assertSuccessful();

    expect(Listing::count())->toBe(3);
});

it('stops reading the site at the limit', function () {
    fakeDimRia();

    $this->artisan('listings:fetch Одеса --limit=1')
        ->expectsOutputToContain('dimria: 1 read, 1 new, 0 already saved')
        ->assertSuccessful();

    // the search and one card
    Http::assertSentCount(2);
});

it('says which cities it knows', function () {
    $this->artisan('listings:fetch Київ')
        ->expectsOutputToContain('Unknown city [Київ]. Known: Одеса')
        ->assertFailed();
});

it('says when no site is read in the city', function () {
    City::factory()->create(['name' => 'Львів']);

    $this->artisan('listings:fetch Львів')
        ->expectsOutputToContain('No sites are read in [Львів]')
        ->assertFailed();
});

it('reports a site failure in one line', function () {
    Http::fake(['dom.ria.com/*' => Http::response('Forbidden', 403)]);

    $this->artisan('listings:fetch Одеса')
        ->expectsOutputToContain('dimria: RequestException')
        ->assertFailed();

    expect(Listing::count())->toBe(0);
});
