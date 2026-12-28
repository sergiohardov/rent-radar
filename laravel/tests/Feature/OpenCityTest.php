<?php

use App\Enums\PlaceKind;
use App\Enums\SourceName;
use App\Models\City;
use Database\Seeders\CitySeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// On the hosting a new city is closed until the bot knows its streets and complexes

beforeEach(function () {
    app()->detectEnvironment(fn () => 'production');
    $this->mapAnswers = true;
    Http::fake([
        'overpass-api.de/*' => fn (Request $request) => $this->mapAnswers
            ? Http::response(['elements' => str_contains($request['data'], 'highway')
                ? [['type' => 'way', 'id' => 1, 'tags' => ['highway' => 'residential', 'name' => 'Хрещатик'], 'geometry' => [['lat' => 50.447, 'lon' => 30.522], ['lat' => 50.449, 'lon' => 30.523]]]]
                : []])
            : Http::response('', 504),
        'dom.ria.com/uk/novostroyki/kiev/*' => Http::response('<!DOCTYPE html><html><body><div><div><div data-tm="catalog-name">ЖК Файна Таун</div><div>від 800 $</div></div><div>Київ, вул. Салютна</div></div></body></html>'),
    ]);
    $this->kyiv = fn (): City => City::firstWhere('name', 'Київ');
});

it('fills the directory of the city and only then opens it', function () {
    app(CitySeeder::class)->run();
    expect(City::searchable()->count())->toBe(0);

    $this->artisan('cities:open Київ kiev')
        ->expectsOutput('Київ is open: 1 streets, 2 landmarks, 58 districts, 1 complexes. Reads: DIM.RIA')
        ->assertSuccessful();

    expect(City::searchable()->pluck('name')->all())->toBe(['Київ'])
        ->and(($this->kyiv)()->places()->where('kind', PlaceKind::Street)->value('name'))->toBe('Хрещатик');
});

it('leaves the city closed when a part of it has not come, and can be run again', function () {
    $this->mapAnswers = false;
    $this->artisan('cities:open Київ kiev')->assertFailed();
    expect(City::searchable()->count())->toBe(0);

    $this->mapAnswers = true;
    $this->artisan('cities:open Київ kiev')->assertSuccessful();

    expect(City::searchable()->count())->toBe(1);
});

it('opens the sites behind the relay as well when there is one', function () {
    config(['sources.relay.url' => 'https://relay.test/relay.php']);

    $this->artisan('cities:open Київ kiev')->assertSuccessful();

    expect(($this->kyiv)()->feeds->where('enabled', true)->pluck('source')->all())->toBe([SourceName::DimRia, SourceName::Lun, SourceName::Olx]);
});

it('does not know a city that is not in the seeder', function () {
    $this->artisan('cities:open Нарнія narnia')->assertFailed();
});
