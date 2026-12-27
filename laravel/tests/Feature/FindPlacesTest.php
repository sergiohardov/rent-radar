<?php

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Services\Places\FindPlaces;
use App\Services\Places\PlaceName;
use Illuminate\Support\Facades\DB;

function place(City $city, string $name, string ...$others): Place
{
    $place = Place::factory()->for($city)->create(['name' => $name]);
    foreach ([$name, ...$others] as $one) {
        $place->names()->firstOrCreate(['normalized' => PlaceName::of($one)->normalized()], ['name' => $one]);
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
    $this->find = fn (string $text) => app(FindPlaces::class)->find($this->odesa, $text)->places->pluck('name')->all();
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

it('offers names that are alike, but is not sure', function (string $text, array $names) {
    place($this->odesa, 'Дерибасівська вулиця');
    place($this->odesa, 'Ольвійська вулиця');

    $found = app(FindPlaces::class)->find($this->odesa, $text);

    expect($found->places->pluck('name')->all())->toBe($names)
        ->and($found->isSure)->toBeFalse();
})->with([
    'the other language' => ['Дерибасовская', ['Дерибасівська вулиця']],
    'a mistake' => ['Дерибайсівська', ['Дерибасівська вулиця']],
    // there is no such street here, so only the person can tell
    'another street' => ['Львівська', ['Ольвійська вулиця']],
]);

it('is sure of a name written in other letters', function () {
    place($this->odesa, 'вулиця Капітана Кузнєцова');

    expect(app(FindPlaces::class)->find($this->odesa, 'вул. Капітана Кузнецова'))
        ->isSure->toBeTrue()
        ->places->toHaveCount(1);
});

it('does not take one number for another', function () {
    place($this->odesa, '54-та лінія');

    expect(($this->find)('53-тя лінія'))->toBe([])
        ->and(($this->find)('54 линия'))->toBe(['54-та лінія']);
});

it('offers a few names, the most alike first', function () {
    foreach (['Мореська', 'Морецька', 'Морелька', 'Моретька', 'Моребька', 'Моремзька'] as $name) {
        place($this->odesa, "{$name} вулиця");
    }

    expect(($this->find)('Морезька'))->toHaveCount(5)->and(($this->find)('Морезька')[0])->toBe('Моремзька вулиця');
});

it('looks among the places of one kind or of all', function () {
    place($this->odesa, 'Садова')->update(['kind' => PlaceKind::District]);
    $find = fn (?PlaceKind $kind) => app(FindPlaces::class)->find($this->odesa, 'Садова', $kind)->places->pluck('name')->all();

    expect($find(PlaceKind::Street))->toBe(['Садова вулиця'])
        ->and($find(PlaceKind::District))->toBe(['Садова'])
        ->and($find(null))->toBe(['Садова', 'Садова вулиця']);
});

it('leaves out what an admin has hidden, unless it is asked for', function () {
    place($this->odesa, 'Школьна вулиця')->hide();

    expect(($this->find)('Школьна'))->toBe([])
        ->and(app(FindPlaces::class)->find($this->odesa, 'Школьна', withHidden: true)->places)->toHaveCount(1);
});

it('shows what is found', function () {
    $this->artisan('places:find', ['name' => 'Катерининська'])
        ->expectsOutputToContain('Катерининська вулиця')
        ->assertSuccessful();
    $this->artisan('places:find', ['name' => 'Сезам'])->expectsOutput('Not in the directory: Сезам')->assertSuccessful();
    $this->artisan('places:find', ['name' => 'Садова', '--city' => 'Лондон'])->assertFailed();
});

it('finds only certain names without display aliases or fuzzy queries', function (string $text, array $expected, int $queries) {
    place($this->odesa, 'Дерибасівська вулиця');
    $directory = app(FindPlaces::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $found = $directory->findSure($this->odesa, $text, PlaceKind::Street);

        expect($found->places->pluck('name')->all())->toBe($expected)
            ->and($found->isSure)->toBe($expected !== [])
            ->and($found->otherNames)->toBe([])
            ->and(DB::getQueryLog())->toHaveCount($queries);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
})->with([
    'exact' => ['Європейська', ['Європейська вулиця'], 1],
    'part of a name' => ['Сахарова', ['вулиця Академіка Сахарова'], 2],
    'parenthetical old name' => ['вул. Невідома(Катерининська)', ['Європейська вулиця'], 2],
    'only alike' => ['Дерибайсівська', [], 2],
    'not a whole word' => ['сад', [], 2],
    'no name' => ['вул.', [], 0],
]);

it('prefers an exact old name over a part of the new name', function () {
    place($this->odesa, 'вулиця Академіка Європейська');

    $found = app(FindPlaces::class)->findSure($this->odesa, 'Академіка(Катерининська)', PlaceKind::Street);

    expect($found->places->pluck('name')->all())->toBe(['Європейська вулиця']);
});

it('checks many names in one alias query, with the same certainty rules', function () {
    place($this->odesa, 'Дерибасівська вулиця');
    place($this->odesa, 'Школьна вулиця')->hide();
    place($this->odesa, 'Аркадія')->update(['kind' => PlaceKind::District]);
    place(City::firstWhere('name', 'Київ'), 'Хрещатик вулиця');
    // The words must be in the same alias, even if aliases belong to the same street.
    place($this->odesa, 'Перша вулиця', 'Травнева вулиця');
    $texts = ['Європейська', 'Сахарова', 'вул. Невідома(Катерининська)', 'Школьна', 'Садова',
        'Дерибайсівська', 'сад', 'Аркадія', 'Хрещатик', 'Перша Травнева', 'вул.', '%', ''];
    $directory = app(FindPlaces::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $known = $directory->knownNames($this->odesa, $texts, PlaceKind::Street);

        expect($known)->toBe(['Європейська', 'Сахарова', 'вул. Невідома(Катерининська)', 'Садова'])
            ->and(DB::getQueryLog())->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    foreach ([false, true] as $withHidden) {
        $expected = array_values(array_filter($texts, fn (string $text): bool => $directory->find($this->odesa, $text, PlaceKind::Street, $withHidden)->isSure));

        expect($directory->knownNames($this->odesa, $texts, PlaceKind::Street, $withHidden))->toBe($expected);
    }

    expect($directory->knownNames($this->odesa, ['Школьна'], PlaceKind::Street, withHidden: true))->toBe(['Школьна'])
        ->and($directory->knownNames($this->odesa, ['Аркадія'], PlaceKind::District))->toBe(['Аркадія'])
        ->and($directory->knownNames(City::firstWhere('name', 'Київ'), ['Хрещатик'], PlaceKind::Street))->toBe(['Хрещатик']);

    // No snapshots are kept beyond the operation.
    place($this->odesa, 'Хрещатик вулиця');
    expect($directory->knownNames($this->odesa, ['Хрещатик'], PlaceKind::Street))->toBe(['Хрещатик']);
});
