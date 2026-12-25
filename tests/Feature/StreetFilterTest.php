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

// A search with streets gets only the flats on them

beforeEach(function () {
    app()->instance(CardSender::class, new FakeCardSender);
    $this->search = Search::factory()->create();
    // The directory of the city, a street by all its names
    $this->street = function (string $name, string ...$others): Place {
        $place = Place::factory()->for($this->search->city)->create(['name' => $name]);
        foreach ([$name, ...$others] as $one) {
            $place->names()->create(['name' => $one, 'normalized' => PlaceName::of($one)->normalized()]);
        }

        return $place;
    };
    $this->sakharova = ($this->street)('вулиця Академіка Сахарова', 'вулиця Горького');
    ($this->street)('Канатна вулиця');
    // What the person has named
    $this->wants = fn (?Place $place, bool $wanted = true, PlaceKind $kind = PlaceKind::Street) => $this->search->places()->create([
        'place_id' => $place?->id, 'kind' => $kind, 'mention' => 'як написала людина', 'wanted' => $wanted,
    ]);
    // A new listing with this street
    $this->comes = function (?string $street): ?Decision {
        MatchListing::dispatchSync(Listing::factory()->for($this->search->city)->create(['street' => $street]));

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

    expect(($this->comes)($street)?->unknown->all())->toBe([Condition::Street]);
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
    'a district beside a street' => [function () {
        ($this->wants)($this->sakharova);
        ($this->wants)(null, kind: PlaceKind::District);
    }],
    'only where not to live' => [fn () => ($this->wants)($this->sakharova, wanted: false)],
]);

it('shows the street in the preview of a search', function () {
    ($this->wants)($this->sakharova);
    Listing::factory()->for($this->search->city)->create(['street' => 'вул. Канатна']);

    $this->artisan("searches:preview {$this->search->id}")
        ->expectsOutputToContain('on: вулиця Академіка Сахарова')
        ->expectsOutputToContain('Rejected: 1 of 1')
        ->expectsOutputToContain('street');
});
