<?php

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Models\PlaceAlias;
use App\Services\Places\FindPlaces;
use Database\Seeders\CitySeeder;
use Database\Seeders\DistrictSeeder;

beforeEach(fn () => $this->seed([CitySeeder::class, DistrictSeeder::class]));

it('knows a district by the names people and sites use', function (string $text, string $name) {
    $found = app(FindPlaces::class)->find(City::firstWhere('name', 'Одеса'), $text, PlaceKind::District);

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

it('tells a borough of Kyiv from the part of the city with a like name', function (string $text, string $name) {
    expect(app(FindPlaces::class)->find(City::firstWhere('name', 'Київ'), $text, PlaceKind::District)->places->pluck('name')->all())->toBe([$name]);
})->with([
    ['Оболонь', 'Оболонь'],
    ['Оболонский район', 'Оболонський'],
    ['Подол', 'Поділ'],
    ['Троещина', 'Троєщина'],
    ['Харьковский массив', 'Харківський'],
]);

it('does not choose for the person when a name is shared', function () {
    expect(app(FindPlaces::class)->find(City::firstWhere('name', 'Одеса'), 'Фонтан', PlaceKind::District)->places->pluck('name')->all())
        ->toBe(['Великий Фонтан', 'Малий Фонтан', 'Середній Фонтан']);
});

it('marks only the official districts as boroughs', function () {
    expect(City::firstWhere('name', 'Одеса')->places()->where('is_borough', true)->orderBy('name')->pluck('name')->all())
        ->toBe(['Київський', 'Пересипський', 'Приморський', 'Хаджибейський']);
});

it('can run again without duplicates', function () {
    $counts = [Place::count(), PlaceAlias::count()];

    $this->seed(DistrictSeeder::class);

    expect([Place::count(), PlaceAlias::count()])->toBe($counts);
});
