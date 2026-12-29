<?php

use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Services\Places\Shape;
use Database\Seeders\LandmarkSeeder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A piece of a street as Overpass gives it, from this point about 100 metres to the north.
 *
 * @param  array<string, string>  $tags  other names
 * @return array<string, mixed>
 */
function way(string $name, float $lat, float $lng = 30.72, array $tags = []): array
{
    return [
        'type' => 'way', 'id' => 1, 'tags' => ['highway' => 'residential', 'name' => $name, ...$tags],
        'geometry' => [['lat' => $lat, 'lon' => $lng], ['lat' => $lat + 0.0009, 'lon' => $lng]],
    ];
}

/**
 * @param  array<string, mixed>  ...$ways
 */
function mapHas(array ...$ways): void
{
    // A new factory: the first fake of an address would win
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['overpass-api.de/*' => fn (Request $request) => Http::response([
        'elements' => str_contains($request['data'], 'highway') ? $ways : [],
    ])]);
}

beforeEach(function () {
    $this->odesa = City::factory()->create(['name' => 'Одеса', 'osm_id' => 1413934]);
});

it('makes one street of its pieces', function () {
    // 46.4809 is where the first one ends; the third is 700 metres away, behind a park
    mapHas(way('Дерибасівська вулиця', 46.48), way('Дерибасівська вулиця', 46.4809), way('Дерибасівська вулиця', 46.488), way('Пушкінська вулиця', 46.48));

    $this->artisan('places:import Одеса')
        ->expectsOutput('Одеса: streets added 2, updated 0, not on the map any more 0')
        ->assertSuccessful();

    $street = Place::firstWhere('name', 'Дерибасівська вулиця');
    expect(Place::count())->toBe(2)
        ->and($street->city_id)->toBe($this->odesa->id)
        ->and($street->shape->lines)->toHaveCount(3)
        ->and($street->shape->lines[0])->toBe([[46.48, 30.72], [46.4809, 30.72]]);
});

it('leaves the districts alone', function () {
    $district = Place::factory()->for($this->odesa)->create(['name' => 'Дерибасівка', 'kind' => PlaceKind::District, 'shape' => null]);
    mapHas(way('Дерибасівка', 46.48));

    $this->artisan('places:import Одеса')
        ->expectsOutput('Одеса: streets added 1, updated 0, not on the map any more 0');

    expect($district->refresh()->shape)->toBeNull();
});

it('gives a line to a street an admin has added and leaves it hidden', function () {
    $added = Place::factory()->for($this->odesa)->create(['name' => 'Садова вулиця', 'shape' => null]);
    $added->hide();
    mapHas(way('Садова вулиця', 46.48));

    $this->artisan('places:import Одеса')->expectsOutput('Одеса: streets added 0, updated 1, not on the map any more 0');

    expect(Place::sole())->shape->not->toBeNull()->hidden_at->not->toBeNull();
});

it('does not mind capital letters', function () {
    mapHas(way('проспект Шевченка', 46.48), way('Проспект Шевченка', 46.4809));

    $this->artisan('places:import Одеса');

    expect(Place::sole())->name->toBe('проспект Шевченка')->shape->lines->toHaveCount(2);
});

it('asks only for the streets inside the city', function () {
    mapHas(way('Дерибасівська вулиця', 46.48));

    $this->artisan('places:import Одеса')->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_contains($request['data'], 'area(3601413934)')
        && str_contains($request['data'], 'residential') && ! str_contains($request['data'], 'footway'));
});

it('does not join two streets with one name', function () {
    mapHas(way('Сонячна вулиця', 46.40), way('Сонячна вулиця', 46.55), way('Сонячна вулиця', 46.4009));

    $this->artisan('places:import Одеса')
        ->expectsOutput('Several streets with one name: Сонячна вулиця')
        ->assertSuccessful();

    expect(Place::pluck('name')->all())->toBe(['Сонячна вулиця', 'Сонячна вулиця'])
        ->and(Place::all()->map(fn (Place $place) => count($place->shape->lines))->sort()->values()->all())->toBe([1, 2]);
});

it('joins two parts when a later piece connects them', function () {
    // 3.3 km apart, and the last one in the middle
    mapHas(way('Довга вулиця', 46.40), way('Довга вулиця', 46.43), way('Довга вулиця', 46.415));

    $this->artisan('places:import Одеса')->assertSuccessful();

    expect(Place::sole()->shape->lines)->toHaveCount(3);
});

it('keeps the ids of the streets at the next import', function () {
    mapHas(way('Сонячна вулиця', 46.40), way('Сонячна вулиця', 46.55), way('Стара вулиця', 46.48));
    $this->artisan('places:import Одеса');
    $before = Place::all()->keyBy(fn (Place $place) => $place->name.$place->shape->lines[0][0][0]);

    // in another order, one is longer, one is new and one has gone
    mapHas(way('Сонячна вулиця', 46.55), way('Сонячна вулиця', 46.5509), way('Сонячна вулиця', 46.40), way('Нова вулиця', 46.48));
    $this->artisan('places:import Одеса')
        ->expectsOutput('Одеса: streets added 1, updated 2, not on the map any more 1');

    expect(Place::count())->toBe(4)
        ->and($before['Сонячна вулиця46.55']->fresh()->shape->lines)->toHaveCount(2)
        ->and($before['Сонячна вулиця46.4']->fresh()->shape->lines[0][0][0])->toBe(46.4)
        ->and($before['Стара вулиця46.48']->fresh())->not->toBeNull();
});

it('gives each of two near namesakes its own street', function () {
    // both saved ones are within 2 km of the found ones, but two found streets are two places
    Place::factory()->for($this->odesa)->create(['name' => 'Лінія', 'shape' => new Shape([[[46.42, 30.72]]])]);
    Place::factory()->for($this->odesa)->create(['name' => 'Лінія', 'shape' => new Shape([[[46.425, 30.72]]])]);
    mapHas(way('Лінія', 46.405), way('Лінія', 46.44));

    $this->artisan('places:import Одеса')->expectsOutput('Одеса: streets added 0, updated 2, not on the map any more 0');

    expect(Place::all()->map(fn (Place $place) => $place->shape->lines[0][0][0])->all())->toBe([46.405, 46.44]);
});

it('leaves the directory as it was when the map fails', function (Closure $answer, string $message) {
    $place = Place::factory()->for($this->odesa)->create();
    Http::fake(['overpass-api.de/*' => $answer]);

    $this->artisan('places:import Одеса')->expectsOutputToContain($message)->assertFailed();

    expect(Place::sole()->shape)->toEqual($place->shape);
})->with([
    'busy' => [fn () => Http::response('', 504), 'OpenStreetMap answers 504'],
    'no connection' => [fn () => throw new ConnectException('Timed out', new PsrRequest('POST', 'overpass')), 'does not answer'],
    'only a part of the data' => [
        fn () => Http::response(['elements' => [way('Дерибасівська вулиця', 46.48)], 'remark' => 'runtime error: Query timed out']),
        'has not finished',
    ],
    'nothing' => [fn () => Http::response(['elements' => []]), 'has found nothing'],
]);

it('saves the Ukrainian, the Russian and the old names once', function () {
    mapHas(
        way('Європейська вулиця', 46.48, tags: ['name:uk' => 'Європейська вулиця', 'name:ru' => 'Европейская улица', 'name:en' => 'Yevropeiska Street', 'name:etymology' => 'Європа']),
        // another piece knows the old ones
        way('Європейська вулиця', 46.4809, tags: [
            'old_name' => 'Катерининська вулиця; вулиця Карла Маркса', 'old_name:ru:-2023-09-27' => 'Екатерининская улица', 'old_name:pl' => 'ulica Katarzyny',
        ]),
    );

    $this->artisan('places:import Одеса');
    $this->artisan('places:import Одеса');

    expect(Place::sole()->names->pluck('normalized', 'name')->all())->toBe([
        // the Russian one is the same, only with another ending
        'Європейська вулиця' => 'evropejska',
        'Катерининська вулиця' => 'katerininska',
        'вулиця Карла Маркса' => 'karla marksa',
        'Екатерининская улица' => 'ekaterininska',
    ]);
});

it('needs a city with a boundary', function () {
    City::factory()->create(['name' => 'Київ']);

    $this->artisan('places:import Київ')->expectsOutputToContain('no number of its boundary')->assertFailed();
    $this->artisan('places:import Лондон')->expectsOutput('No city Лондон')->assertFailed();
    Http::assertNothingSent();
});

it('adds the landmarks and the sea', function () {
    // the names people use may come first
    $this->seed(LandmarkSeeder::class);
    Http::swap(new Factory);
    Http::fake(['overpass-api.de/*' => fn (Request $request) => Http::response(['elements' => match (true) {
        str_contains($request['data'], 'highway') => [way('Дерибасівська вулиця', 46.48)],
        str_contains($request['data'], 'coastline') => [
            ['type' => 'way', 'id' => 5, 'tags' => ['natural' => 'coastline'], 'geometry' => [['lat' => 46.49, 'lon' => 30.75], ['lat' => 46.48, 'lon' => 30.76]]],
            ['type' => 'way', 'id' => 6, 'tags' => ['natural' => 'coastline'], 'geometry' => [['lat' => 46.40, 'lon' => 30.75], ['lat' => 46.39, 'lon' => 30.76]]],
        ],
        default => [
            ['type' => 'node', 'id' => 1, 'lat' => 46.4668, 'lon' => 30.7407, 'tags' => ['railway' => 'station', 'name' => 'Одеса-Головна']],
            ['type' => 'relation', 'id' => 3, 'tags' => ['amenity' => 'university', 'name' => 'Політех'], 'bounds' => ['minlat' => 46.4, 'minlon' => 30.6, 'maxlat' => 46.6, 'maxlon' => 30.8], 'members' => [['type' => 'relation']]],
            ['type' => 'relation', 'id' => 2, 'tags' => ['leisure' => 'park', 'name' => 'Парк Шевченка', 'name:ru' => 'Парк Шевченко'], 'members' => [
                ['type' => 'way', 'role' => 'outer', 'geometry' => [['lat' => 46.48, 'lon' => 30.75], ['lat' => 46.481, 'lon' => 30.75]]],
                ['type' => 'node', 'role' => 'label'],
            ]],
        ],
    }])]);

    $this->artisan('places:import Одеса')
        ->expectsOutput('Одеса: streets added 1, updated 0, not on the map any more 0')
        // the rest of the names of the seeder are not in this answer
        ->expectsOutput('Одеса: landmarks added 3, updated 1, not on the map any more 4')
        ->assertSuccessful();

    $landmarks = Place::where('kind', PlaceKind::Landmark)->whereNotNull('shape')->get()->keyBy('name');
    expect($landmarks->map(fn (Place $place) => $place->shape->lines)->all())->toEqual([
        'Одеса-Головна' => [[[46.4668, 30.7407]]],
        // only its bounds are known
        'Політех' => [[[46.5, 30.7]]],
        'Парк Шевченка' => [[[46.48, 30.75], [46.481, 30.75]]],
        'Море' => [[[46.49, 30.75], [46.48, 30.76]], [[46.40, 30.75], [46.39, 30.76]]],
    ])->and($landmarks['Одеса-Головна']->names->pluck('name')->all())->toContain('Вокзал');
});

it('knows where ВДНГ is: on the map it is a neighbourhood, not a landmark', function () {
    $kyiv = City::firstWhere('name', 'Київ') ?? City::factory()->create(['name' => 'Київ']);
    $this->seed(LandmarkSeeder::class);

    $place = $kyiv->places()->where('name', 'ВДНГ')->sole();
    expect($place->shape->lines)->toBe([[[50.3809, 30.4766]]]);

    // the point an admin has moved stays
    $place->update(['shape' => Shape::point(50.38, 30.48)]);
    $this->seed(LandmarkSeeder::class);
    expect($place->refresh()->shape->lines)->toBe([[[50.38, 30.48]]]);
});

it('measures how far places are', function () {
    $odesa = new Shape([[[46.4825, 30.7233]]]);

    // a hundredth of a degree: 1.1 km to the north, but only 0.77 km to the east. The second point is alone
    expect(round($odesa->distanceTo(new Shape([[[46.4925, 30.7233]]]))))->toBe(1113.0)
        ->and(round($odesa->distanceTo(new Shape([[[46.4825, 30.7333]], [[40.0, 30.0]]]))))->toBe(767.0);
});
