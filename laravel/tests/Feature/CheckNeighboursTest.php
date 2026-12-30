<?php

use App\Enums\Condition;
use App\Enums\DistrictDoubt;
use App\Enums\NeighbourTrust;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

// Where flats of two districts stand among each other, a district trusts the houses around less

beforeEach(function () {
    $this->city = City::factory()->create(['name' => 'Одеса']);
    $district = function (string $name, bool $isBorough = false): Place {
        $place = Place::factory()->for($this->city)->create(['kind' => PlaceKind::District, 'name' => $name, 'is_borough' => $isBorough]);
        $place->addName($name);

        return $place;
    };
    $this->fontan = $district('Великий Фонтан');
    $district('Аркадія');
    $district('Приморський', isBorough: true);
    // So many flats of the district, with one of its houses around or without
    $this->flats = fn (int $count, bool $isFound, array $fields = []) => Listing::factory()->count($count)->for($this->city)->create([
        'status' => 'active', 'district' => 'Великий Фонтан', 'street' => 'вул. Левітана', 'address' => 'вул. Левітана, 1 · Великий Фонтан',
        'nearby_districts' => ['districts' => [['Аркадія'], ['Аркадія'], [$isFound ? 'Великий Фонтан' : 'Аркадія']], 'boroughs' => []], ...$fields,
    ]);
    $this->withoutHouse = ['address' => 'вул. Левітана · Великий Фонтан'];
    $this->trust = function (): NeighbourTrust {
        $this->artisan('places:check-neighbours')->assertSuccessful();

        return $this->fontan->refresh()->neighbour_trust;
    };
});

it('trusts the houses around while no more than a tenth of the flats are lost', function () {
    ($this->flats)(27, true);
    ($this->flats)(3, false);

    expect(($this->trust)())->toBe(NeighbourTrust::Full);
});

it('trusts them only for a flat with a house, when most of the lost have none', function () {
    ($this->flats)(26, true);
    ($this->flats)(3, false, $this->withoutHouse);
    ($this->flats)(1, false);

    $this->artisan('places:check-neighbours')->expectsOutput('Одеса: houses around are trusted otherwise: Великий Фонтан - with house');
    expect($this->fontan->refresh()->neighbour_trust)->toBe(NeighbourTrust::WithHouse);
});

it('does not trust them at all when those with a house are lost too', function () {
    ($this->flats)(26, true);
    ($this->flats)(4, false);

    expect(($this->trust)())->toBe(NeighbourTrust::None);
});

it('trusts them again when it gets better', function () {
    $this->fontan->forceFill(['neighbour_trust' => NeighbourTrust::None])->save();
    ($this->flats)(30, true);

    expect(($this->trust)())->toBe(NeighbourTrust::Full);
});

it('does not judge by a few flats', function () {
    ($this->flats)(29, false);

    expect(($this->trust)())->toBe(NeighbourTrust::Full);
});

it('does not count those that are not lost: too few houses, the text names it, no point, not active', function (array $fields) {
    ($this->flats)(26, true);
    ($this->flats)(4, false, $fields);

    expect(($this->trust)())->toBe(NeighbourTrust::Full);
})->with([
    'two houses' => [['nearby_districts' => ['districts' => [['Аркадія'], ['Аркадія']], 'boroughs' => []]]],
    'the text' => [['description' => 'Здам квартиру на Великому Фонтані']],
    'no point' => [['nearby_districts' => null]],
    'not active' => [['status' => 'inactive']],
]);

it('rejects a flat of an unknown district by the trust', function (NeighbourTrust $trust, bool $hasHouse, ?string $district, bool $passes) {
    $this->fontan->forceFill(['neighbour_trust' => $trust])->save();
    $search = Search::factory()->for($this->city)->create();
    $search->places()->create(['place_id' => $this->fontan->id, 'kind' => PlaceKind::District, 'mention' => 'на Фонтане', 'wanted' => true]);
    $flat = ($this->flats)(1, false, ['district' => $district, ...($hasHouse ? [] : $this->withoutHouse)])->sole();

    $result = app(FieldFilter::class)->check($search->load('places.place.city', 'places.place.names'), $flat);

    expect($result->passes())->toBe($passes)
        ->and($result->unknown)->toBe($passes ? [Condition::Place] : [])
        ->and($result->districtDoubt)->toBe($passes ? DistrictDoubt::Unconfirmed : null);
})->with([
    'full' => [NeighbourTrust::Full, false, 'Приморський', false],
    'with a house, it has one' => [NeighbourTrust::WithHouse, true, 'Приморський', false],
    'with a house, it has none' => [NeighbourTrust::WithHouse, false, 'Приморський', true],
    'none' => [NeighbourTrust::None, true, 'Приморський', true],
    // The word of the site needs no neighbours
    'none, but the site names another' => [NeighbourTrust::None, false, 'Аркадія', false],
]);

it('is run every night', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_contains((string) $event->command, 'places:check-neighbours'));

    expect($event->expression)->toBe('40 4 * * *');
});
