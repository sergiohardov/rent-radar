<?php

use App\Enums\PlaceKind;
use App\Filament\Resources\PlaceRequests\Pages\ListPlaceRequests;
use App\Filament\Resources\PlaceRequests\PlaceRequestResource;
use App\Jobs\TellPlaceAdded;
use App\Models\Admin;
use App\Models\City;
use App\Models\Place;
use App\Models\PlaceRequest;
use App\Models\User;
use App\Services\Places\FindPlaces;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(Admin::factory()->create());
    // Another city goes first, so a wrong default would be seen
    City::factory()->create(['name' => 'Київ']);
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
    $this->ask = fn (string $mention, ?User $user = null) => PlaceRequest::ask($user ?? User::factory()->create(), $this->odesa, PlaceKind::Complex, $mention);
    ($this->ask)('Кадор Сити');
    $this->request = PlaceRequest::sole();
    $this->act = fn (string $action, array $data = []) => Livewire::test(ListPlaceRequests::class)
        ->callAction(TestAction::make($action)->table($this->request), $data);
    $this->found = fn () => app(FindPlaces::class)->find($this->odesa, 'Кадор Сити', PlaceKind::Complex);
});

it('keeps one request for all who ask for a place, and a person once', function () {
    $user = User::factory()->create();
    ($this->ask)('ЖК Кадор Сити', $user);
    ($this->ask)('кадор сити', $user);

    expect(PlaceRequest::sole())->mention->toBe('Кадор Сити')
        ->users->toHaveCount(2);
    Livewire::test(ListPlaceRequests::class)->assertTableColumnStateSet('users_count', 2, $this->request);
});

it('adds the place with the words of the person in the form', function () {
    Livewire::test(ListPlaceRequests::class)
        ->mountAction(TestAction::make('add')->table($this->request))
        ->assertSchemaStateSet(['city_id' => $this->odesa->id, 'kind' => 'complex', 'name' => 'Кадор Сити'])
        // the name is corrected, and the bot still knows what the person has written
        ->fillForm(['name' => 'ЖК Kadorr City'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $place = Place::sole();
    expect($place->only('city_id', 'kind', 'name'))->toBe(['city_id' => $this->odesa->id, 'kind' => PlaceKind::Complex, 'name' => 'ЖК Kadorr City'])
        ->and(($this->found)()->isSure)->toBeTrue()
        ->and($this->request->refresh())->place_id->toBe($place->id)->closed_at->not->toBeNull();
});

it('checks the new place as in the section of places', function () {
    ($this->act)('add', ['street' => 'вул. Сезамова'])->assertHasActionErrors(['street']);

    expect(Place::count())->toBe(0)->and($this->request->refresh()->closed_at)->toBeNull();
});

it('gives one more name to a place that is there', function () {
    $place = Place::factory()->for($this->odesa)->create(['kind' => PlaceKind::Complex, 'name' => 'ЖК Kadorr City']);
    $place->addName($place->name);

    ($this->act)('link', ['place_id' => $place->id])->assertHasNoActionErrors();

    expect(($this->found)()->places->sole()->id)->toBe($place->id)
        ->and($this->request->refresh()->place_id)->toBe($place->id);
});

it('tells everyone who has asked, but not about a declined request', function () {
    ($this->ask)('Кадор Сити', $second = User::factory()->create());
    $place = Place::factory()->for($this->odesa)->create(['kind' => PlaceKind::Complex]);

    ($this->act)('link', ['place_id' => $place->id]);

    Queue::assertPushed(TellPlaceAdded::class, 2);
    Queue::assertPushed(fn (TellPlaceAdded $job) => $job->user->is($second));

    ($this->ask)('Сезам');
    PlaceRequest::firstWhere('mention', 'Сезам')->decline();
    Queue::assertPushed(TellPlaceAdded::class, 2);
});

it('declines a request, and it stays declined', function () {
    ($this->act)('decline');
    ($this->ask)('Кадор Сити');

    expect($this->request->refresh())->closed_at->not->toBeNull()->place_id->toBeNull()
        ->and(PlaceRequestResource::getNavigationBadge())->toBeNull();
});

it('shows what waits for an answer, the rest without the filter', function () {
    expect(PlaceRequestResource::getNavigationBadge())->toBe('1');
    $this->request->decline();

    Livewire::test(ListPlaceRequests::class)
        ->assertCountTableRecords(0)
        ->removeTableFilter('open')
        ->assertCountTableRecords(1)
        ->assertSee('Відхилено')
        ->assertActionHidden(TestAction::make('add')->table($this->request))
        ->assertActionHidden(TestAction::make('link')->table($this->request))
        ->assertActionHidden(TestAction::make('decline')->table($this->request));
});
