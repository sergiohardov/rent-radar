<?php

use App\Enums\PlaceKind;
use App\Filament\Resources\Places\Pages\ListPlaces;
use App\Models\Admin;
use App\Models\City;
use App\Models\Place;
use App\Services\Places\FindPlaces;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

function directoryPlace(City $city, PlaceKind $kind, string $name, string ...$others): Place
{
    $place = Place::factory()->for($city)->create(['kind' => $kind, 'name' => $name, 'shape' => null]);
    $place->setOtherNames($others);

    return $place;
}

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
    $this->street = directoryPlace($this->odesa, PlaceKind::Street, 'Європейська вулиця', 'Екатерининская улица');
    $this->complex = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Сорок третя перлина');
    $this->complex->update(['street' => 'вул. Сезамова']);
    $this->edit = fn (Place $place, array $data) => Livewire::test(ListPlaces::class)
        ->callAction(TestAction::make('edit')->table($place), $data);
});

it('finds a place by any of its names', function (string $search, string $found) {
    $places = ['street' => $this->street, 'complex' => $this->complex];

    Livewire::test(ListPlaces::class)
        ->searchTable($search)
        ->assertCanSeeTableRecords([$places[$found]])
        ->assertCountTableRecords(1);
})->with([
    'the present name' => ['Європейська', 'street'],
    'the old one in Russian' => ['Екатерининская', 'street'],
    'a part of a word' => ['катерин', 'street'],
    'the number in digits' => ['43 жемчужина', 'complex'],
    'the number in words' => ['Сорок третя', 'complex'],
]);

it('shows the places of one kind', function () {
    Livewire::test(ListPlaces::class)
        ->filterTable('kind', PlaceKind::Complex->value)
        ->assertCanSeeTableRecords([$this->complex])
        ->assertCanNotSeeTableRecords([$this->street]);
});

it('adds a place the bot then finds', function () {
    Livewire::test(ListPlaces::class)
        ->callAction('create', ['kind' => 'complex', 'name' => 'ЖК Kadorr City', 'names' => ['Кадор Сити'], 'street' => 'Екатерининская'])
        ->assertHasNoActionErrors();

    $place = Place::latest('id')->first();
    expect($place->only('city_id', 'kind', 'name', 'street'))
        ->toBe(['city_id' => $this->odesa->id, 'kind' => PlaceKind::Complex, 'name' => 'ЖК Kadorr City', 'street' => 'Екатерининская'])
        ->and(app(FindPlaces::class)->find($this->odesa, 'Кадор Сити', PlaceKind::Complex)->places->sole()->id)->toBe($place->id);
});

it('does not add what would not be found or is there already', function (array $data, string $field, string $message) {
    $page = Livewire::test(ListPlaces::class)
        ->callAction('create', ['kind' => 'complex', 'name' => 'ЖК Родос', ...$data])
        ->assertHasActionErrors([$field]);

    expect($page->errors()->all())->toBe([$message])
        ->and(Place::count())->toBe(2);
})->with([
    'no name' => [['name' => ''], 'name', 'Заповніть це поле.'],
    'only the kind' => [['name' => 'ЖК'], 'name', 'Тут немає самої назви.'],
    'the same place' => [['name' => 'ЖК Сорок третя перлина'], 'name', 'Таке місце вже є. Можливо, його приховано.'],
    'a street not in the directory' => [['street' => 'вул. Сезамова'], 'street', 'Такої вулиці немає в довіднику. Спочатку додайте її.'],
]);

it('does not accept an empty other name', function () {
    $page = Livewire::test(ListPlaces::class)->callAction('create', ['name' => 'Садова вулиця', 'names' => ['вул.']]);

    expect($page->errors()->all())->toBe(['Тут немає самої назви.'])
        ->and(Place::count())->toBe(2);
});

it('changes the other names, but not the main one', function () {
    ($this->edit)($this->street, ['names' => ['Катерининська вулиця']])->assertHasNoActionErrors();

    expect($this->street->refresh()->names->pluck('name')->all())->toBe(['Європейська вулиця', 'Катерининська вулиця'])
        ->and($this->street->name)->toBe('Європейська вулиця');
});

it('asks for a known street only when it is changed', function () {
    // The imported street is unknown, that must not stop the admin from adding a name
    ($this->edit)($this->complex, ['names' => ['Аркада']])->assertHasNoActionErrors();
    ($this->edit)($this->complex, ['street' => 'вул. Невідома'])->assertHasActionErrors(['street']);
    ($this->edit)($this->complex, ['street' => 'вул. Європейська'])->assertHasNoActionErrors();

    expect($this->complex->refresh())->street->toBe('вул. Європейська')
        ->names->toHaveCount(2);
});

it('hides a place and brings it back', function () {
    $hide = TestAction::make('hide')->table($this->street);
    $unhide = TestAction::make('unhide')->table($this->street);

    Livewire::test(ListPlaces::class)->assertActionHidden($unhide)->callAction($hide)->assertActionHidden($hide);
    expect($this->street->refresh()->hidden_at)->not->toBeNull();

    Livewire::test(ListPlaces::class)->filterTable('hidden')->assertCountTableRecords(1)->callAction($unhide);
    expect($this->street->refresh()->hidden_at)->toBeNull();
});

it('shows the complexes whose street the bot does not know', function () {
    $known = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Родос');
    $known->update(['street' => 'вул. Європейська']);
    $oldName = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Акрополь');
    $oldName->update(['street' => 'вул. Невідома(Екатерининская)']);
    $this->street->hide();
    directoryPlace($this->odesa, PlaceKind::Street, 'вулиця Академіка Сахарова');
    $part = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Перлина');
    $part->update(['street' => 'Сахарова']);
    directoryPlace($this->odesa, PlaceKind::District, 'Сезамова');
    $without = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Острови');
    $alike = directoryPlace($this->odesa, PlaceKind::Complex, 'ЖК Аркада');
    $alike->update(['street' => 'Європей']);
    $kyiv = City::factory()->create(['name' => 'Київ']);
    $wrongCity = directoryPlace($kyiv, PlaceKind::Complex, 'ЖК Європа');
    $wrongCity->update(['street' => 'Європейська']);

    Livewire::test(ListPlaces::class)
        ->filterTable('unknown_street')
        ->assertCanSeeTableRecords([$this->complex, $without, $alike, $wrongCity])
        ->assertCanNotSeeTableRecords([$known, $oldName, $part])
        ->assertCountTableRecords(4);
});

it('adds a landmark by its coordinates', function () {
    $add = fn (string $point) => Livewire::test(ListPlaces::class)->callAction('create', ['kind' => 'landmark', 'name' => 'Парк Сезам', 'point' => $point]);

    $add('біля моря')->assertHasActionErrors(['point']);
    $add('46.4825, 30.7233')->assertHasNoActionErrors();

    expect(Place::firstWhere('name', 'Парк Сезам')->shape->lines)->toBe([[[46.4825, 30.7233]]]);
});
