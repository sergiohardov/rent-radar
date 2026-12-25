<?php

use App\Models\City;
use App\Models\Place;
use App\Places\FindPlaces;
use App\Places\PlaceName;

function place(City $city, string $name, string ...$others): Place
{
    $place = Place::factory()->for($city)->create(['name' => $name]);
    foreach ([$name, ...$others] as $one) {
        $place->names()->create(['name' => $one, 'normalized' => PlaceName::of($one)->normalized]);
    }

    return $place;
}

beforeEach(function () {
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
    place($this->odesa, 'вулиця Академіка Сахарова', 'улица Академика Сахарова');
    place($this->odesa, 'Європейська вулиця', 'Европейская улица', 'Катерининська вулиця', 'Екатерининская улица');
    place($this->odesa, 'вулиця Нафтовиків');
    place($this->odesa, 'провулок Нафтовиків');
    place($this->odesa, 'Садова вулиця');
    place(City::factory()->create(['name' => 'Київ']), 'Садова вулиця');
    $this->find = fn (string $text) => app(FindPlaces::class)->find($this->odesa, $text)->pluck('name')->all();
});

it('finds a street by any of its names', function (string $text, array $names) {
    expect(($this->find)($text))->toBe($names);
})->with([
    'as on the map' => ['Європейська вулиця', ['Європейська вулиця']],
    'in Russian' => ['ул. Европейская', ['Європейська вулиця']],
    'the old name' => ['Катерининська', ['Європейська вулиця']],
    'the old name of a site' => ['вул. Невідома(Катерининська)', ['Європейська вулиця']],
    'without the title' => ['Сахарова', ['вулиця Академіка Сахарова']],
    'not a part of a word' => ['сад', []],
    'only in this city' => ['Садова', ['Садова вулиця']],
    'unknown' => ['вулиця Сезам', []],
    'nothing' => ['вул.', []],
    'signs of a search in the database' => ['%', []],
]);

it('tells a street from a lane when the kind is named', function () {
    expect(($this->find)('вул. Нафтовиків'))->toBe(['вулиця Нафтовиків'])
        ->and(($this->find)('пер. Нафтовиків'))->toBe(['провулок Нафтовиків'])
        // then the person chooses
        ->and(($this->find)('Нафтовиків'))->toBe(['вулиця Нафтовиків', 'провулок Нафтовиків'])
        // the kind is wrong, the name is enough
        ->and(($this->find)('просп. Нафтовиків'))->toHaveCount(2);
});

it('prefers the whole name to a part of it', function () {
    place($this->odesa, 'вулиця Сахарова');

    expect(($this->find)('Сахарова'))->toBe(['вулиця Сахарова']);
});

it('shows what is found', function () {
    $this->artisan('places:find', ['name' => 'Катерининська'])
        ->expectsOutputToContain('Европейская улица, Катерининська вулиця')
        ->assertSuccessful();
    $this->artisan('places:find', ['name' => 'Сезам'])->expectsOutput('Not in the directory: Сезам')->assertSuccessful();
    $this->artisan('places:find', ['name' => 'Садова', '--city' => 'Лондон'])->assertFailed();
});
