<?php

use App\Models\City;
use App\Models\Place;
use App\Models\PlaceAlias;
use App\Places\FindPlaces;
use App\Places\PlaceKind;
use Database\Seeders\CitySeeder;
use Database\Seeders\DistrictSeeder;

beforeEach(fn () => $this->seed([CitySeeder::class, DistrictSeeder::class]));

it('knows a district by the names people and sites use', function (string $text, string $name) {
    $found = app(FindPlaces::class)->find(City::sole(), $text, PlaceKind::District);

    expect($found->isSure)->toBeTrue()
        ->and($found->places->pluck('name')->all())->toBe([$name]);
})->with([
    ['Черёмушки', 'Черемушки'],
    ['посёлок Котовского', 'Селище Котовського'],
    ['Містечко Котовського', 'Селище Котовського'],
    ['поскот', 'Селище Котовського'],
    ['жилмассив Таирова', 'Таїрова'],
    ['Приморский район', 'Приморський'],
    ['Суворовский район', 'Пересипський'],
    ['Пересыпь', 'Пересип'],
    ['Отрада', 'Отрада'],
]);

it('does not choose for the person when a name is shared', function () {
    expect(app(FindPlaces::class)->find(City::sole(), 'Фонтан', PlaceKind::District)->places->pluck('name')->all())
        ->toBe(['Великий Фонтан', 'Малий Фонтан', 'Середній Фонтан']);
});

it('marks only the official districts as boroughs', function () {
    expect(Place::where('is_borough', true)->orderBy('name')->pluck('name')->all())
        ->toBe(['Київський', 'Пересипський', 'Приморський', 'Хаджибейський']);
});

it('can run again without duplicates', function () {
    $counts = [Place::count(), PlaceAlias::count()];

    $this->seed(DistrictSeeder::class);

    expect([Place::count(), PlaceAlias::count()])->toBe($counts);
});
