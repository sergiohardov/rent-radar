<?php

use App\Enums\SourceName;
use App\Models\City;
use App\Models\Feed;
use Database\Seeders\CitySeeder;
use Illuminate\Database\UniqueConstraintViolationException;

it('adds the cities with their sites', function () {
    $this->seed(CitySeeder::class);

    expect(City::orderBy('id')->pluck('name')->all())->toBe(['Одеса', 'Київ']);
    $odesa = City::firstWhere('name', 'Одеса');
    expect($odesa->only('name', 'region', 'osm_id'))->toBe(['name' => 'Одеса', 'region' => 'Одеська область', 'osm_id' => 1413934])
        ->and($odesa->feeds->map->only('source', 'params', 'enabled')->all())->toBe([
            ['source' => SourceName::DimRia, 'params' => ['state_id' => 12, 'city_id' => 12], 'enabled' => true],
            ['source' => SourceName::Lun, 'params' => ['geo_id' => 10016589], 'enabled' => true],
            ['source' => SourceName::Olx, 'params' => ['region_id' => 9, 'city_id' => 62], 'enabled' => true],
        ]);
});

it('keeps a new city closed on the hosting, and leaves an open one as it is', function () {
    app()->detectEnvironment(fn () => 'production');
    $odesa = City::factory()->create(['name' => 'Одеса', 'region' => 'Одеська область']);
    $odesa->feeds()->create(['source' => SourceName::DimRia, 'params' => [], 'enabled' => true]);

    app(CitySeeder::class)->run();

    expect(City::searchable()->pluck('name')->all())->toBe(['Одеса']);
});

it('can run again without duplicates and keeps what an admin has turned off', function () {
    $this->seed(CitySeeder::class);
    Feed::firstWhere('source', SourceName::Lun)->update(['enabled' => false]);
    $this->seed(CitySeeder::class);

    expect(City::count())->toBe(2)
        ->and(City::first()->feeds->where('enabled', true)->pluck('source')->values()->all())->toBe([SourceName::DimRia, SourceName::Olx]);
});

it('lets a city have one feed per site', function () {
    $this->seed(CitySeeder::class);

    City::first()->feeds()->create(['source' => SourceName::DimRia, 'params' => ['state_id' => 1, 'city_id' => 1]]);
})->throws(UniqueConstraintViolationException::class);
