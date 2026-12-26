<?php

use App\Models\City;
use App\Models\Feed;
use App\Sources\SourceName;
use Database\Seeders\CitySeeder;
use Illuminate\Database\UniqueConstraintViolationException;

it('adds Odesa with its sites', function () {
    $this->seed(CitySeeder::class);

    $odesa = City::sole();

    expect($odesa->only('name', 'region', 'osm_id'))->toBe(['name' => 'Одеса', 'region' => 'Одеська область', 'osm_id' => 1413934])
        ->and($odesa->feeds->map->only('source', 'params', 'enabled')->all())->toBe([
            ['source' => SourceName::DimRia, 'params' => ['state_id' => 12, 'city_id' => 12], 'enabled' => true],
            ['source' => SourceName::Lun, 'params' => ['geo_id' => 10016589], 'enabled' => true],
            ['source' => SourceName::Olx, 'params' => ['region_id' => 9, 'city_id' => 62], 'enabled' => true],
        ]);
});

it('does not turn on the sites that refuse the hosting until there is a relay', function (?string $relay, array $enabled) {
    app()->detectEnvironment(fn () => 'production');
    config(['sources.relay.url' => $relay]);

    app(CitySeeder::class)->run();

    expect(Feed::where('enabled', true)->pluck('source')->all())->toBe($enabled);
})->with([
    'none' => [null, [SourceName::DimRia]],
    'with a relay' => ['https://relay.test/relay.php', [SourceName::DimRia, SourceName::Lun, SourceName::Olx]],
]);

it('can run again without duplicates and keeps what an admin has turned off', function () {
    $this->seed(CitySeeder::class);
    Feed::firstWhere('source', SourceName::Lun)->update(['enabled' => false]);
    $this->seed(CitySeeder::class);

    expect(City::count())->toBe(1)
        ->and(Feed::where('enabled', true)->pluck('source')->all())->toBe([SourceName::DimRia, SourceName::Olx]);
});

it('lets a city have one feed per site', function () {
    $this->seed(CitySeeder::class);

    City::sole()->feeds()->create(['source' => SourceName::DimRia, 'params' => ['state_id' => 1, 'city_id' => 1]]);
})->throws(UniqueConstraintViolationException::class);
