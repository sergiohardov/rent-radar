<?php

use App\Enums\PlaceKind;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Services\Matching\PlaceFilter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function () {
    $this->kyiv = City::factory()->create(['name' => 'Київ']);
    $this->district = function (string $name, bool $isBorough = false, ?City $city = null): Place {
        $place = Place::factory()->for($city ?? $this->kyiv)->create(['kind' => PlaceKind::District, 'name' => $name, 'is_borough' => $isBorough, 'shape' => null]);
        $place->addName($name);

        return $place;
    };
    $this->listed = fn (?string $district, array $fields = []) => Listing::factory()->for($this->kyiv)->create(['district' => $district, ...$fields]);
});

it('adds the districts a site has named and the directory does not know', function () {
    ($this->district)('Печерський', isBorough: true);
    ($this->district)('Лісовий');
    // the borough, one known by another name, a new one twice, nothing and not a name
    array_map($this->listed, ['Печерський', 'Лісовий Масив', 'Черепанова гора', 'Черепанова гора', null, 'район']);

    $this->artisan('places:add-districts')->expectsOutput('Київ: districts added 1: Черепанова гора')->assertSuccessful();

    $added = Place::where('name', 'Черепанова гора')->sole();
    expect($added)->kind->toBe(PlaceKind::District)->is_borough->toBeFalse()->shape->toBeNull()
        ->and($added->names->pluck('normalized')->all())->toBe(['cerepanova gora'])
        ->and(Place::count())->toBe(3);
});

it('can run again without duplicates', function () {
    ($this->district)('Печерський', isBorough: true);
    ($this->listed)('Черепанова гора');

    $this->artisan('places:add-districts');
    $this->artisan('places:add-districts')->doesntExpectOutputToContain('added')->assertSuccessful();

    expect(Place::count())->toBe(2);
});

it('does not bring back a district an admin has hidden', function () {
    ($this->district)('Печерський', isBorough: true);
    ($this->district)('Монтажник')->hide();
    ($this->listed)('Монтажник');

    $this->artisan('places:add-districts');

    expect(Place::where('name', 'Монтажник')->sole()->hidden_at)->not->toBeNull();
});

it('waits for the boroughs of a city: without them a borough would be taken for a small district', function () {
    ($this->listed)('Печерський');

    $this->artisan('places:add-districts')->assertSuccessful();

    expect(Place::count())->toBe(0);
});

it('does not trust OLX: it names only boroughs', function () {
    ($this->district)('Печерський', isBorough: true);
    ($this->listed)('Радянський', ['source' => SourceName::Olx]);

    $this->artisan('places:add-districts');

    expect(Place::count())->toBe(1);
});

it('lets the bot tell a flat of the new district from the others', function () {
    ($this->district)('Печерський', isBorough: true);
    $wanted = ($this->district)('Оболонь');
    $flat = ($this->listed)('Черепанова гора');
    $search = Search::factory()->for($this->kyiv)->create();
    $search->places()->create(['place_id' => $wanted->id, 'kind' => PlaceKind::District, 'mention' => 'Оболонь', 'wanted' => true]);
    $suits = fn () => app(PlaceFilter::class)->suits($search->refresh(), $flat);
    expect($suits())->toBeNull();

    $this->artisan('places:add-districts');

    expect($suits())->toBeFalse();
});

it('is run every hour', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_contains((string) $event->command, 'places:add-districts'));

    expect($event->expression)->toBe('0 * * * *');
});
