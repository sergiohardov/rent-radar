<?php

use App\Jobs\MatchListing;
use App\Matching\Condition;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Places\PlaceKind;
use App\Places\PlaceName;
use App\Telegram\CardSender;
use Tests\Fakes\FakeCardSender;

// A search with streets and districts gets only the flats there

beforeEach(function () {
    app()->instance(CardSender::class, new FakeCardSender);
    $this->search = Search::factory()->create();
    // The directory of the city, a place by all its names
    $place = function (array $fields, string ...$names): Place {
        $place = Place::factory()->for($this->search->city)->create(['name' => $names[0], ...$fields]);
        foreach ($names as $one) {
            $place->names()->create(['name' => $one, 'normalized' => PlaceName::of($one)->normalized()]);
        }

        return $place;
    };
    $this->street = fn (string ...$names) => $place([], ...$names);
    $this->district = fn (string ...$names) => $place(['kind' => PlaceKind::District], ...$names);
    $this->borough = fn (string ...$names) => $place(['kind' => PlaceKind::District, 'is_borough' => true], ...$names);
    $this->sakharova = ($this->street)('вулиця Академіка Сахарова', 'вулиця Горького');
    ($this->street)('Канатна вулиця');
    // What the person has named
    $this->wants = fn (?Place $place, bool $wanted = true, PlaceKind $kind = PlaceKind::Street) => $this->search->places()->create([
        'place_id' => $place?->id, 'kind' => $kind, 'mention' => 'як написала людина', 'wanted' => $wanted,
    ]);
    // A new listing with this street and district
    $this->comes = function (?string $street, ?string $district = null): ?Decision {
        MatchListing::dispatchSync(Listing::factory()->for($this->search->city)->create(['street' => $street, 'district' => $district]));

        return Decision::first();
    };
});

it('takes a flat on the street, however the site writes it', function (string $street) {
    ($this->wants)($this->sakharova);

    expect(($this->comes)($street)?->unknown->all())->toBe([]);
})->with(['вул. Академіка Сахарова', 'Академика Сахарова улица', 'вул. Сахарова', 'вул. Горького', 'вул. Нова(Горького)']);

it('leaves out a flat on another street', function () {
    ($this->wants)($this->sakharova);

    expect(($this->comes)('вул. Канатна'))->toBeNull();
});

it('takes any of the streets', function () {
    ($this->wants)($this->sakharova);
    ($this->wants)(($this->street)('Садова вулиця'));

    expect(($this->comes)('вул. Садова'))->not->toBeNull();
});

it('does not lose a flat when it cannot tell the street', function (?string $street) {
    ($this->wants)($this->sakharova);

    expect(($this->comes)($street)?->unknown->all())->toBe([Condition::Place]);
})->with([
    'the site does not say' => [null],
    'not in the directory' => ['вул. Сезамова'],
    // it may be a mistake or another street
    'only alike' => ['вул. Канатова'],
]);

it('takes both of two streets with one name', function () {
    ($this->wants)(($this->street)('Сонячна вулиця'));
    ($this->street)('Сонячна вулиця');

    expect(($this->comes)('вул. Сонячна')?->unknown->all())->toBe([]);
});

it('looks in the whole city when it does not know the place', function (Closure $wants) {
    $wants->call($this);

    expect(($this->comes)('вул. Канатна')?->unknown->all())->toBe([]);
})->with([
    'no places' => [fn () => null],
    'a street the person goes on without' => [fn () => ($this->wants)(null)],
    'a complex beside a street' => [function () {
        ($this->wants)($this->sakharova);
        ($this->wants)(null, kind: PlaceKind::Complex);
    }],
    'only where not to live' => [fn () => ($this->wants)($this->sakharova, wanted: false)],
]);

it('takes a flat in the district, whatever the street is', function (string $district) {
    ($this->wants)(($this->district)('Слобідка', 'Слободка'), kind: PlaceKind::District);

    expect(($this->comes)('вул. Канатна', $district)?->unknown->all())->toBe([]);
})->with(['Слобідка', 'Слободка', 'район Слобідка']);

it('leaves out a flat in another district', function () {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->district)('Таїрова');

    expect(($this->comes)('вул. Канатна', 'Таїрова'))->toBeNull();
});

it('does not lose a flat when it cannot tell the district', function (?string $district) {
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->borough)('Приморський');

    expect(($this->comes)('вул. Канатна', $district)?->unknown->all())->toBe([Condition::Place]);
})->with([
    'the site does not say' => [null],
    'not in the directory' => ['Сезам'],
    // Аркадія is in it, and so are many others
    'only the borough' => ['Приморський'],
]);

it('tells one borough from another, but not what is inside', function () {
    ($this->wants)(($this->borough)('Приморський'), kind: PlaceKind::District);
    ($this->borough)('Київський');
    ($this->district)('Аркадія');

    expect(($this->comes)('вул. Канатна', 'Київський'))->toBeNull()
        ->and(($this->comes)('вул. Канатна', 'Аркадія')?->unknown->all())->toBe([Condition::Place]);
});

it('takes a flat on the street or in the district when the person has named both', function (?string $street, ?string $district, ?array $unknown) {
    ($this->wants)($this->sakharova);
    ($this->wants)(($this->district)('Аркадія'), kind: PlaceKind::District);
    ($this->district)('Таїрова');

    expect(($this->comes)($street, $district)?->unknown->all())->toBe($unknown);
})->with([
    'on the street' => ['вул. Сахарова', 'Таїрова', []],
    'in the district' => ['вул. Канатна', 'Аркадія', []],
    'in none' => ['вул. Канатна', 'Таїрова', null],
    'maybe in the district' => ['вул. Канатна', null, [Condition::Place]],
]);

it('looks on the street the person has chosen for an unknown district', function () {
    // "район Сахарова"
    ($this->wants)($this->sakharova, kind: PlaceKind::District);

    expect(($this->comes)('вул. Канатна', 'Таїрова'))->toBeNull()
        ->and(($this->comes)('вул. Сахарова', 'Таїрова'))->not->toBeNull();
});

it('shows the street in the preview of a search', function () {
    ($this->wants)($this->sakharova);
    Listing::factory()->for($this->search->city)->create(['street' => 'вул. Канатна']);

    $this->artisan("searches:preview {$this->search->id}")
        ->expectsOutputToContain('in: вулиця Академіка Сахарова')
        ->expectsOutputToContain('Rejected: 1 of 1')
        ->expectsOutputToContain('place');
});
