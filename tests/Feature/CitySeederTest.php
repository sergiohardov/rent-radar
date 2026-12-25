<?php

use App\Models\City;
use App\Models\Feed;
use App\Sources\SourceName;
use Database\Seeders\CitySeeder;
use Illuminate\Database\UniqueConstraintViolationException;

it('adds Odesa with its DIM.RIA feed', function () {
    $this->seed(CitySeeder::class);

    $odesa = City::sole();
    $feed = $odesa->feeds()->sole();

    expect($odesa->only('name', 'region'))->toBe(['name' => 'Одеса', 'region' => 'Одеська область'])
        ->and($odesa->osm_id)->toBe(1413934)
        ->and($feed->source)->toBe(SourceName::DimRia)
        ->and($feed->params)->toBe(['state_id' => 12, 'city_id' => 12]);
});

it('can run again without duplicates', function () {
    $this->seed(CitySeeder::class);
    $this->seed(CitySeeder::class);

    expect(City::count())->toBe(1)
        ->and(Feed::count())->toBe(1);
});

it('lets a city have one feed per site', function () {
    $this->seed(CitySeeder::class);

    City::sole()->feeds()->create(['source' => SourceName::DimRia, 'params' => ['state_id' => 1, 'city_id' => 1]]);
})->throws(UniqueConstraintViolationException::class);
