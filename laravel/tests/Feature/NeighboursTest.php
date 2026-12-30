<?php

use App\Enums\PlaceKind;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Services\Places\Neighbours;

// What the site names at the houses around a flat

beforeEach(function () {
    $this->city = City::factory()->create();
    Place::factory()->for($this->city)->create(['kind' => PlaceKind::District, 'name' => 'Приморський', 'is_borough' => true])->addName('Приморський');
    // A flat so many metres to the north of the one we look at
    $this->flat = fn (int $metres, ?string $district, array $fields = []) => Listing::factory()->for($this->city)->create([
        'latitude' => 46.4 + $metres / 111_320, 'longitude' => 30.7, 'district' => $district, ...$fields,
    ]);
    $this->around = fn (Listing $flat) => app(Neighbours::class)->districtsAround($flat);
});

it('takes the five nearest houses, the nearest first', function () {
    $flat = ($this->flat)(0, 'Приморський');
    foreach ([600 => 'Центр', 100 => 'Аркадія', 500 => 'Отрада', 200 => 'Аркадія', 400 => 'Ланжерон', 300 => 'Малий Фонтан'] as $metres => $district) {
        ($this->flat)($metres, $district);
    }

    expect(($this->around)($flat))->toBe(['districts' => [['Аркадія'], ['Аркадія'], ['Малий Фонтан'], ['Ланжерон'], ['Отрада']], 'boroughs' => []]);
});

it('does not ask the same house: its flats are mistaken together', function () {
    $flat = ($this->flat)(0, 'Центр', ['complex' => 'ЖК Родос']);
    ($this->flat)(30, 'Отрада');
    ($this->flat)(300, 'Ланжерон', ['complex' => 'ЖК Родос']);
    ($this->flat)(100, 'Аркадія');

    expect(($this->around)($flat)['districts'])->toBe([['Аркадія']]);
});

it('takes a house once, with all the names its owners give', function () {
    $flat = ($this->flat)(0, null);
    ($this->flat)(100, 'Аркадія');
    ($this->flat)(120, 'Центр');
    ($this->flat)(200, 'Отрада', ['complex' => 'ЖК Родос']);
    ($this->flat)(400, 'Отрада', ['complex' => 'ЖК Родос']);

    expect(($this->around)($flat)['districts'])->toBe([['Аркадія', 'Центр'], ['Отрада']]);
});

it('keeps boroughs apart: they do not take the place of small districts', function () {
    $flat = ($this->flat)(0, null);
    foreach (range(1, 6) as $i) {
        ($this->flat)($i * 50, 'Приморський');
    }
    ($this->flat)(900, 'Аркадія');

    expect(($this->around)($flat))->toBe(['districts' => [['Аркадія']], 'boroughs' => array_fill(0, 5, ['Приморський'])]);
});

it('looks no further than a kilometre, in the same city and on the same site', function () {
    $flat = ($this->flat)(0, null);
    ($this->flat)(1010, 'Аркадія');
    // In the corner of the square, 1.27 km away
    ($this->flat)(900, 'Центр', ['longitude' => 30.7 + 900 / 111_320 / cos(deg2rad(46.4))]);
    ($this->flat)(100, 'Отрада', ['city_id' => City::factory()]);
    ($this->flat)(100, 'Ланжерон', ['source' => SourceName::Lun]);
    ($this->flat)(100, null);

    expect(($this->around)($flat))->toBe(['districts' => [], 'boroughs' => []]);
});

it('knows nothing about a flat without a point', function () {
    ($this->flat)(100, 'Аркадія');

    expect(($this->around)(($this->flat)(0, null, ['latitude' => null, 'longitude' => null])))->toBeNull();
});
