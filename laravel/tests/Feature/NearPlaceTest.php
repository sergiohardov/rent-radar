<?php

use App\Contracts\CardSender;
use App\Enums\Condition;
use App\Enums\PlaceKind;
use App\Jobs\MatchListing;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use App\Services\Places\Shape;
use App\Services\Places\Whereabouts;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeCardSender;

// "Up to a kilometre from the park", "between these streets", a point on the map

/** Metres to the north and to the east of the park, in the degrees of Odesa */
function at(int $north, int $east): array
{
    return [46.48 + $north / 111_320, 30.72 + $east / 76_660];
}

beforeEach(function () {
    app()->instance(CardSender::class, new FakeCardSender);
    $this->search = Search::factory()->create();
    $this->place = fn (string $name, ?array $line, PlaceKind $kind = PlaceKind::Street, ?string $street = null) => tap(
        Place::factory()->for($this->search->city)->create(['name' => $name, 'kind' => $kind, 'street' => $street, 'shape' => $line === null ? null : new Shape([$line])]),
        fn (Place $place) => $place->addName($name),
    );
    $this->park = ($this->place)('Парк Перемоги', [at(0, 0)], PlaceKind::Landmark);
    ($this->place)('Близька вулиця', [at(100, -300), at(100, 300)]);
    ($this->place)('Далека вулиця', [at(5000, -300), at(5000, 300)]);
    // both ends are far, the middle is near
    ($this->place)('Довга вулиця', [at(300, -4000), at(300, 4000)]);
    ($this->place)('ЖК Сезам', null, PlaceKind::Complex, street: 'Далека вулиця');
    $this->wants = fn (array $place) => $this->search->places()->create(['kind' => PlaceKind::Landmark, 'mention' => 'там', 'wanted' => true, ...$place]);
    $this->unknown = function (array $listing): ?array {
        MatchListing::dispatchSync(Listing::factory()->for($this->search->city)->create($listing));

        return Decision::first()?->unknown->all();
    };
});

dataset('streets', [
    'near' => [['street' => 'Близька вулиця'], []],
    'far' => [['street' => 'Далека вулиця'], null],
    // the house may be at any end of it
    'only a part of it is near' => [['street' => 'Довга вулиця'], [Condition::Place]],
    'not known' => [['street' => 'Нова вулиця'], [Condition::Place]],
    'a complex, by its street' => [['complex' => 'ЖК Сезам'], null],
]);

it('measures from a landmark to the street', function (array $listing, ?array $unknown) {
    ($this->wants)(['place_id' => $this->park->id, 'radius' => 1000]);

    expect(($this->unknown)($listing))->toBe($unknown);
})->with('streets');

it('looks a kilometre around a landmark chosen for another kind of place', function () {
    ($this->wants)(['place_id' => $this->park->id, 'kind' => PlaceKind::District]);

    expect(($this->unknown)(['street' => 'Близька вулиця']))->toBe([])
        ->and($this->search->places->sole()->reach())->toBe(1000);
});

it('measures from a point on the map', function (array $listing, ?array $unknown) {
    ($this->wants)(['kind' => PlaceKind::Point, 'radius' => 1000, 'shape' => Shape::point(...at(0, 0))]);

    expect(($this->unknown)($listing))->toBe($unknown);
})->with('streets');

it('looks inside a block between streets', function (array $listing, ?array $unknown) {
    ($this->wants)(['kind' => PlaceKind::Block, 'shape' => new Shape([[at(-500, -500), at(-500, 500), at(500, 500), at(500, -500), at(-500, -500)]])]);

    expect(($this->unknown)($listing))->toBe($unknown);
})->with('streets');

it('takes the street itself and those around it', function () {
    $near = Place::firstWhere('name', 'Близька вулиця');
    ($this->wants)(['place_id' => $near->id, 'kind' => PlaceKind::Street, 'radius' => 500]);

    expect(($this->unknown)(['street' => 'Близька вулиця']))->toBe([])
        ->and(($this->unknown)(['street' => 'Далека вулиця']))->toBe([]);
    expect(Decision::count())->toBe(1);
});

it('leaves out what is near a place the person does not want', function () {
    ($this->wants)(['place_id' => $this->park->id, 'radius' => 1000, 'wanted' => false]);

    expect(($this->unknown)(['street' => 'Близька вулиця']))->toBeNull()
        ->and(($this->unknown)(['street' => 'Далека вулиця']))->toBe([]);
});

it('looks in the place itself when there is nothing to measure from', function () {
    $district = ($this->place)('Аркадія', null, PlaceKind::District);
    ($this->wants)(['place_id' => $district->id, 'kind' => PlaceKind::District, 'radius' => 1000]);

    expect(($this->unknown)(['street' => 'Далека вулиця', 'district' => 'Аркадія']))->toBe([]);
});

it('reuses found and absent directory geometry across searches in one field filter pass', function (bool $known) {
    $street = $known ? 'Далека вулиця' : 'Нова вулиця';
    $reference = ($this->place)('ЖК Якір', null, PlaceKind::Complex, street: $street);
    $other = Search::factory()->for($this->search->city)->create();

    foreach ([[$this->search, 1000], [$other, 6000]] as [$search, $radius]) {
        $search->places()->create(['kind' => PlaceKind::Complex, 'mention' => 'ЖК Якір', 'wanted' => true, 'place_id' => $reference->id, 'radius' => $radius]);
        $search->load('places.place.city', 'places.place.names');
    }

    $listing = Listing::factory()->for($this->search->city)->create(['street' => 'Близька вулиця', 'complex' => 'ЖК Невідомий'])->load('city');
    $filter = app(FieldFilter::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $first = $filter->check($this->search, $listing);
        expect($first->failed)->toBe($known ? [Condition::Place] : [])
            ->and($first->unknown)->toBe($known ? [] : [Condition::Place])
            ->and(DB::getQueryLog())->not->toBeEmpty();

        DB::flushQueryLog();
        $second = $filter->check($other, $listing);
        expect($second->failed)->toBe([])
            ->and($second->unknown)->toBe($known ? [] : [Condition::Place])
            ->and(DB::getQueryLog())->toHaveCount(0);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    if (! $known) {
        ($this->place)($street, [at(100, -300), at(100, 300)]);
        expect(app(Whereabouts::class)->of($reference))->not->toBeNull()
            ->and(app(FieldFilter::class)->check($this->search, $listing)->unknown)->toBe([]);
    }
})->with(['known street' => [true], 'unknown street' => [false]]);
