<?php

use App\Models\City;
use App\Models\Listing;
use App\Models\Place;
use App\Places\PlaceKind;
use App\Sources\SourceName;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A page of the catalogue, only what the import reads and what is around it.
 *
 * @param  array<string, string>  $complexes  the name => the address
 */
function cataloguePage(array $complexes): string
{
    $cards = '';
    foreach ($complexes as $name => $address) {
        $cards .= '<div><div class="a"><div data-tm="catalog-name">'.e($name).'</div><div>від 800 $ <span> · <!-- -->від 910 грн за м²</span></div></div>'
            ."<div class=\"b\">{$address}</div><div class=\"c\"><span>Гаражі</span></div></div>";
    }

    return "<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body>{$cards}</body></html>";
}

/**
 * @param  array<string, string>  ...$pages
 */
function catalogueHas(array ...$pages): void
{
    // After the last page the site shows the first one again
    Http::fake(['dom.ria.com/uk/novostroyki/odessa/*' => fn (Request $request) => Http::response(cataloguePage($pages[$request['page'] - 1] ?? $pages[0]))]);
}

beforeEach(function () {
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
});

it('reads all the pages of the catalogue', function () {
    catalogueHas(
        ["ЖК Дев'ята перлина" => 'Одеса<!-- -->, бул. Французький', 'ЖК Одеська Чайка' => 'Крижанівка<!-- -->, вул. Академіка Сахарова'],
        ['ЖК Острови' => 'Одеса'],
    );

    $this->artisan('places:import-complexes Одеса odessa')->expectsOutput('Одеса: complexes added 3, already saved 0')->assertSuccessful();

    expect(Place::where('kind', PlaceKind::Complex)->orderBy('id')->pluck('street', 'name')->all())->toBe([
        "ЖК Дев'ята перлина" => 'бул. Французький', 'ЖК Одеська Чайка' => 'вул. Академіка Сахарова', 'ЖК Острови' => null,
    ])
        ->and(Place::first()->names->pluck('normalized')->all())->toBe(['9 perlina']);
    Http::assertSentCount(3);
});

it('can run again without duplicates', function () {
    catalogueHas(['ЖК Родос' => 'Одеса<!-- -->, вул. Академіка Сахарова']);

    $this->artisan('places:import-complexes Одеса odessa');
    $this->artisan('places:import-complexes Одеса odessa')->expectsOutput('Одеса: complexes added 0, already saved 1');

    expect(Place::sole()->names)->toHaveCount(1);
});

it('keeps what an admin has changed', function () {
    catalogueHas(['ЖК Родос' => 'Одеса<!-- -->, вул. Помилкова', 'ЖК Острови' => 'Одеса<!-- -->, вул. Канатна']);
    $rhodes = Place::factory()->for($this->odesa)->create(['kind' => PlaceKind::Complex, 'name' => 'ЖК Родос', 'street' => 'вул. Генуезька']);
    $rhodes->hide();
    $islands = Place::factory()->for($this->odesa)->create(['kind' => PlaceKind::Complex, 'name' => 'ЖК Острови']);

    $this->artisan('places:import-complexes Одеса odessa');

    expect($rhodes->refresh())->street->toBe('вул. Генуезька')->hidden_at->not->toBeNull()
        // there was none
        ->and($islands->refresh()->street)->toBe('вул. Канатна');
});

it('adds the complexes named in saved listings, with the street most owners name', function () {
    catalogueHas(['ЖК Родос' => 'Одеса<!-- -->, вул. Канатна']);
    $listed = fn (array $fields) => Listing::factory()->for($this->odesa)->create($fields);
    foreach (['вул. Нова', 'вул. Садова', 'вул. Садова'] as $street) {
        $listed(['source' => SourceName::Lun, 'complex' => 'ЖК Сезам', 'street' => $street]);
    }
    $listed(['complex' => 'ЖК Родос']);
    // not a name
    $listed(['complex' => 'ЖК']);
    Listing::factory()->create(['complex' => 'ЖК В іншому місті']);

    $this->artisan('places:import-complexes Одеса odessa')->expectsOutput('From the saved listings: 1');

    expect(Place::orderBy('id')->pluck('street', 'name')->all())->toBe(['ЖК Родос' => 'вул. Канатна', 'ЖК Сезам' => 'вул. Садова']);
});

it('leaves the directory as it was when the site fails', function (string $body, int $status) {
    Http::fake(['dom.ria.com/*' => Http::response($body, $status)]);

    $this->artisan('places:import-complexes Одеса odessa')->expectsOutputToContain('The directory stays as it was.')->assertFailed();

    expect(Place::count())->toBe(0);
})->with([
    'an error' => ['', 500],
    'a bot check instead of the catalogue' => ['<html><body>Are you a robot?</body></html>', 200],
]);

it('needs a known city', function () {
    $this->artisan('places:import-complexes Лондон london')->expectsOutput('No city Лондон')->assertFailed();
});
