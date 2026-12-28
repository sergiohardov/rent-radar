<?php

use App\Enums\DraftStep;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Models\PlaceRequest;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use Tests\Fakes\FakeDescriptionReader;

// A person names a street or a district: the bot finds it in the directory or asks

function street(City $city, string $name, string ...$others): Place
{
    $place = Place::factory()->for($city)->create(['name' => $name]);
    foreach ([$name, ...$others] as $one) {
        $place->names()->create(['name' => $one, 'normalized' => PlaceName::of($one)->normalized()]);
    }

    return $place;
}

function district(City $city, string $name, string ...$others): Place
{
    $place = street($city, $name, ...$others);
    $place->update(['kind' => PlaceKind::District]);

    return $place;
}

function named(string $mention, bool $wanted = true, PlaceKind $kind = PlaceKind::Street): MentionedPlace
{
    return new MentionedPlace($mention, null, $wanted, $kind);
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->sakharova = street($this->odesa, 'вулиця Академіка Сахарова');
    $this->oil = street($this->odesa, 'вулиця Нафтовиків');
    $this->oilLane = street($this->odesa, 'провулок Нафтовиків');
    SearchDraft::factory()->create(['user_id' => $this->user->id]);
    // The person describes the flat, and the model has read these places in it
    $this->describe = function (MentionedPlace ...$places) {
        modelUnderstands(FakeDescriptionReader::description(places: $places));

        return say('Двушка в Одессе на этих улицах');
    };
});

it('shows the street it has found and keeps it in the search', function () {
    ($this->describe)(named('Сахарова'))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Де саме:</b>\n• вулиця Академіка Сахарова\n\nЯкщо все правильно"), 1);

    $draft = SearchDraft::sole();
    press("draft:confirm:{$draft->id}:{$draft->version()}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• вулиця Академіка Сахарова'), 1);

    expect(Search::sole()->places->sole()->only('place_id', 'kind', 'mention', 'wanted'))->toBe([
        'place_id' => $this->sakharova->id, 'kind' => PlaceKind::Street, 'mention' => 'Сахарова', 'wanted' => true,
    ]);
});

it('asks when several streets have such a name', function () {
    ($this->describe)(named('Нафтовиків'))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'За назвою «Нафтовиків» є кілька місць.')
            && array_slice(array_keys(buttonsIn($request)), 0, 3) === ['вулиця Нафтовиків', 'провулок Нафтовиків', 'Не враховувати це місце'], 1);

    $draft = SearchDraft::sole();
    expect($draft->step())->toBe(DraftStep::Place);

    press("draft:place:{$draft->id}:{$this->oilLane->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>')
            && str_contains($request->getRaw('text'), '• провулок Нафтовиків'), 1);
    expect($draft->refresh()->description->places[0]->placeId)->toBe($this->oilLane->id);
});

it('asks when the name is only alike', function () {
    ($this->describe)(named('Нефтовиків'))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Місця «Нефтовиків» у місті Одеса я не знаю. Можливо, ви мали на увазі')
            // a street goes before a lane
            && array_keys(buttonsIn($request)) === ['вулиця Нафтовиків', 'провулок Нафтовиків', 'Попросити додати', 'Не враховувати це місце', 'Скасувати'], 1);

    expect(SearchDraft::sole()->step())->toBe(DraftStep::Place);
});

it('says by which name it has found a renamed street', function () {
    street($this->odesa, 'Італійська вулиця', 'Пушкінська вулиця');

    // for sure
    ($this->describe)(named('Пушкінська'))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Італійська вулиця (Пушкінська)'), 1);
    // and when it is only alike
    modelUnderstands(FakeDescriptionReader::description(places: [named('Пушкарська')]));
    say('Пушкарська')
        ->assertRaw(fn ($request) => array_key_first(buttonsIn($request)) === 'Італійська вулиця (Пушкінська вулиця)', 1);
});

it('asks to write in other words when it does not know the street', function () {
    ($this->describe)(named('Сезам <b>'))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Не знаю місця «Сезам &lt;b&gt;» у місті Одеса.')
            && array_keys(buttonsIn($request)) === ['Попросити додати', 'Не враховувати це місце', 'Скасувати'], 1);

    $reader = modelUnderstands(FakeDescriptionReader::description(places: [named('Сахарова')]));
    say('Сахарова')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• вулиця Академіка Сахарова'), 1);

    // the model learns which place the answer is about
    expect($reader->texts)->toBe(["Двушка в Одессе на этих улицах\nМісце «Сезам <b>»: Сахарова"]);
});

it('passes the request to an admin and goes on without the place', function () {
    ($this->describe)(named('ЖК Сезам <b>', kind: PlaceKind::Complex), named('Сахарова'));
    $draft = SearchDraft::sole();

    press("draft:ask-place:{$draft->id}:{$draft->version()}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), "Передав адміністратору прохання додати «ЖК Сезам &lt;b&gt;». Напишу вам, коли місце додадуть. Поки що не враховую його.\n\n<b>Зрозумів так</b>"), 1);

    $request = PlaceRequest::sole();
    expect($request->only('city_id', 'kind', 'mention', 'closed_at'))
        ->toBe(['city_id' => $this->odesa->id, 'kind' => PlaceKind::Complex, 'mention' => 'ЖК Сезам <b>', 'closed_at' => null])
        ->and($request->users->sole()->is($this->user))->toBeTrue()
        ->and($draft->refresh()->step())->toBe(DraftStep::Confirm);
});

it('does not ask twice under an old message', function () {
    ($this->describe)(named('Сезам'), named('Нарнія'));
    $draft = SearchDraft::sole();
    $button = "draft:ask-place:{$draft->id}:{$draft->version()}";

    press($button);
    // now the bot asks about the other one
    press($button)->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Не знаю місця «Нарнія»'), 1);

    expect(PlaceRequest::pluck('mention')->all())->toBe(['Сезам']);
});

it('goes on without the street when the person says so', function () {
    ($this->describe)(named('Сезам'), named('Сахарова'));
    $draft = SearchDraft::sole();

    press("draft:no-place:{$draft->id}:{$draft->version()}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• Сезам - поки що не враховую\n• вулиця Академіка Сахарова"), 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->places->pluck('place_id')->all())->toBe([null, $this->sakharova->id]);
});

it('finds a place the person went on without, once it is in the directory', function () {
    ($this->describe)(named('ЖК Сезам', kind: PlaceKind::Complex), named('Нарнія'));
    $draft = SearchDraft::sole();
    press("draft:no-place:{$draft->id}:{$draft->version()}");
    press("draft:no-place:{$draft->id}:{$draft->refresh()->version()}");
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");
    $search = Search::sole();

    $complex = street($this->odesa, 'ЖК Сезам');
    $complex->update(['kind' => PlaceKind::Complex]);
    press("search:change:{$search->id}");
    modelUnderstands(FakeDescriptionReader::description(places: [named('ЖК Сезам', kind: PlaceKind::Complex), named('Нарнія')]));

    // the other one is still unknown, and the bot does not ask about it again
    say('ЖК Сезам')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• ЖК Сезам\n• Нарнія - поки що не враховую\n\nЯкщо все правильно"), 1);
    expect(array_column(SearchDraft::sole()->description->places, 'placeId'))->toBe([$complex->id, null]);
});

it('asks about one street at a time and never twice', function () {
    ($this->describe)(named('Нафтовиків'), named('Сезам'));
    $draft = SearchDraft::sole();
    $old = $draft->version();

    press("draft:place:{$draft->id}:{$this->oil->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '«Сезам»'), 1);
    // the buttons of the first question are old now
    press("draft:place:{$draft->id}:{$this->oilLane->id}");
    press("draft:no-place:{$draft->id}:{$old}");
    expect($draft->refresh()->step())->toBe(DraftStep::Place)
        ->and($draft->description->places[0]->placeId)->toBe($this->oil->id);
    press("draft:no-place:{$draft->id}:{$draft->version()}");

    // a correction makes the model read all of it again
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, places: [named('Нафтовиків'), named('Сезам')]));
    say('до 17')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>')
        && str_contains($request->getRaw('text'), '• вулиця Нафтовиків'), 1);
});

it('takes namesakes for one street: a listing does not tell them apart', function () {
    street($this->odesa, 'Сонячна вулиця');
    street($this->odesa, 'Сонячна вулиця');

    ($this->describe)(named('Сонячна'))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Сонячна вулиця'), 1);
});

it('finds a district', function () {
    $slobidka = district($this->odesa, 'Слобідка', 'Слободка');

    ($this->describe)(named('Слободка', kind: PlaceKind::District))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• Слобідка (Слободка)\n\nЯкщо все правильно"), 1);

    expect(SearchDraft::sole()->description->places[0]->placeId)->toBe($slobidka->id);
});

it('finds a complex whatever way its number is written', function () {
    $complex = street($this->odesa, 'ЖК Сорок третя перлина');
    $complex->update(['kind' => PlaceKind::Complex]);

    ($this->describe)(named('43 жемчужина', kind: PlaceKind::Complex))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• ЖК Сорок третя перлина\n\nЯкщо все правильно"), 1);

    expect(SearchDraft::sole()->description->places[0]->placeId)->toBe($complex->id);
});

it('tells a district from a street with the same name', function () {
    $street = street($this->odesa, 'вулиця Шкільний');
    $district = district($this->odesa, 'Шкільний');

    ($this->describe)(named('Шкільний'), named('Шкільний район', kind: PlaceKind::District));

    expect(array_column(SearchDraft::sole()->description->places, 'placeId'))->toBe([$street->id, $district->id]);
});

it('offers a street when there is no such district', function () {
    ($this->describe)(named('район Сахарова', kind: PlaceKind::District))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Місця «район Сахарова» у місті Одеса я не знаю.')
            && array_keys(buttonsIn($request)) === ['вулиця Академіка Сахарова', 'Попросити додати', 'Не враховувати це місце', 'Скасувати'], 1);

    $draft = SearchDraft::sole();
    press("draft:place:{$draft->id}:{$this->sakharova->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• вулиця Академіка Сахарова'), 1);
});

it('finds a landmark and says how far from it', function () {
    $park = street($this->odesa, 'Парк Перемоги', 'Парк Победы');
    $park->update(['kind' => PlaceKind::Landmark]);
    $near = new MentionedPlace('парк Победы', null, true, PlaceKind::Landmark, radius: 800);

    ($this->describe)($near, new MentionedPlace('Сахарова', null, true, PlaceKind::Street, radius: 1500))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• Парк Перемоги (парк Победы), до 800 м навколо\n• вулиця Академіка Сахарова, до 1,5 км навколо\n\nЯкщо все правильно"), 1);

    $draft = SearchDraft::sole();
    press("draft:confirm:{$draft->id}:{$draft->version()}");
    expect(Search::sole()->places->pluck('radius', 'place_id')->all())->toBe([$park->id => 800, $this->sakharova->id => 1500]);
});

it('means the district when a landmark has the same name', function () {
    $district = district($this->odesa, 'Аркадія');
    street($this->odesa, 'Аркадія')->update(['kind' => PlaceKind::Landmark]);

    // the model has taken it for the beach
    ($this->describe)(new MentionedPlace('Аркадия', null, true, PlaceKind::Landmark, radius: 1000))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• Аркадія\n\nЯкщо"), 1);

    expect(SearchDraft::sole()->description->places[0]->placeId)->toBe($district->id);
});

it('means the station when it is named so', function () {
    district($this->odesa, 'Оболонь');
    $station = street($this->odesa, 'Оболонь');
    $station->update(['kind' => PlaceKind::Landmark]);

    ($this->describe)(new MentionedPlace('метро Оболонь', null, true, PlaceKind::Landmark, radius: 1000));

    expect(SearchDraft::sole()->description->places[0]->placeId)->toBe($station->id);
});

it('says when it cannot measure from a place', function () {
    // the map has no boundary for most districts
    district($this->odesa, 'Слобідка')->update(['shape' => null]);

    ($this->describe)(new MentionedPlace('Слобідка', null, true, PlaceKind::District, radius: 1000))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Слобідка - лише саме місце, відстань від нього порахувати не можу'), 1);
});

it('draws a block between streets', function () {
    $line = fn (string $name, array $from, array $to) => street($this->odesa, $name)->update(['shape' => new Shape([[$from, $to]])]);
    $line('Канатна вулиця', [46.47, 30.75], [46.49, 30.75]);
    $line('Успенська вулиця', [46.475, 30.73], [46.475, 30.76]);
    $line('Базарна вулиця', [46.488, 30.76], [46.47, 30.735]);
    $block = fn (string ...$streets) => new MentionedPlace('між цими вулицями', null, true, PlaceKind::Block, streets: $streets);

    ($this->describe)($block('Канатна', 'Успенська', 'Базарна'))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• між цими вулицями\n\nЯкщо все правильно"), 1);
    $draft = SearchDraft::sole();
    press("draft:confirm:{$draft->id}:{$draft->version()}");
    // three corners, and the first one again
    expect(Search::sole()->places->sole()->shape->lines[0])->toHaveCount(4);
});

it('asks to write in other words when the streets do not close a block', function (array $streets) {
    ($this->describe)(new MentionedPlace('між ними', null, true, PlaceKind::Block, streets: $streets))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Не можу окреслити «між ними»')
            // an admin has nothing to add
            && array_keys(buttonsIn($request)) === ['Не враховувати це місце', 'Скасувати'], 1);
})->with([
    'one is unknown' => [['Сахарова', 'Сезам', 'Нарнія']],
    'only two' => [['вулиця Нафтовиків', 'Сахарова']],
]);

it('takes a point from the map', function () {
    ($this->describe)(named('Сахарова'));
    say(['location' => ['latitude' => 46.4825, 'longitude' => 30.7233]])
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• вулиця Академіка Сахарова\n• точка на карті, до 1 км навколо"));

    // the next one is in its place
    say(['location' => ['latitude' => 46.5, 'longitude' => 30.7]]);
    $draft = SearchDraft::sole();
    expect($draft->description->places)->toHaveCount(2);

    // the model reads the words again and keeps it by its name, the point itself is ours
    modelUnderstands(FakeDescriptionReader::description(places: [new MentionedPlace('точка на карті', null, true, PlaceKind::Point, radius: 500)]));
    say('лише 500 метрів від точки, Сахарова не треба');
    $draft->refresh();
    press("draft:confirm:{$draft->id}:{$draft->version()}");
    expect(Search::sole()->places->sole())->radius->toBe(500)->kind->toBe(PlaceKind::Point)->shape->toEqual(Shape::point(46.5, 30.7));
});

it('does not take a point far from the streets of the city', function () {
    ($this->describe)(named('Сахарова'));

    // Lviv
    say(['location' => ['latitude' => 49.84, 'longitude' => 24.03]])
        ->assertReplyText(__('draft.place.far'));

    expect(SearchDraft::sole()->description->places)->toHaveCount(1);
});

it('takes a point in place of a name it does not know', function () {
    ($this->describe)(named('Сезам'));

    say(['location' => ['latitude' => 46.4825, 'longitude' => 30.7233]])
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Де саме:</b>\n• точка на карті, до 1 км навколо"));
});

it('does not take a point the model has made up', function () {
    ($this->describe)(new MentionedPlace('точка на карті', null, true, PlaceKind::Point, radius: 1000));

    expect(SearchDraft::sole()->description->places)->toBe([]);
});

it('waits for the description before a point', function () {
    say(['location' => ['latitude' => 46.4825, 'longitude' => 30.7233]])
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Спочатку опишіть квартиру словами'));
});

it('finds a place the person does not want, or asks about it', function () {
    ($this->describe)(named('Сахарова', wanted: false), named('Сезам', wanted: false))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Не знаю місця «Сезам» у місті Одеса.'), 1);
    $draft = SearchDraft::sole();

    press("draft:no-place:{$draft->id}:{$draft->version()}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• крім: вулиця Академіка Сахарова\n• крім: Сезам - поки що не враховую\n\nЯкщо все правильно"), 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->places->map->only('place_id', 'wanted')->all())->toBe([
        ['place_id' => $this->sakharova->id, 'wanted' => false],
        ['place_id' => null, 'wanted' => false],
    ]);
});

it('looks for the street in the city the person has chosen', function () {
    $kyiv = cityWithFeed('Київ');
    $inKyiv = street($kyiv, 'вулиця Академіка Сахарова');
    modelUnderstands(FakeDescriptionReader::description(cities: [], places: [named('Сахарова')]));
    say('Двушка на Сахарова');
    $draft = SearchDraft::sole();

    press("draft:city:{$draft->id}:{$kyiv->id}");
    expect($draft->refresh()->description->places[0]->placeId)->toBe($inKyiv->id);

    modelUnderstands(FakeDescriptionReader::description(cities: ['Одеса'], places: $draft->description->places));
    say('ні, в Одесі');
    expect($draft->refresh()->description->places[0]->placeId)->toBe($this->sakharova->id);
});

it('keeps the street when the search is changed by buttons', function () {
    ($this->describe)(named('Сахарова'));
    $draft = SearchDraft::sole();
    press("draft:confirm:{$draft->id}:{$draft->version()}");
    $search = Search::sole();

    press("search:change:{$search->id}");
    $draft = SearchDraft::sole();
    press("draft:rooms:{$draft->id}:3");
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect($search->refresh()->rooms_min)->toBe(3)
        ->and($search->places->sole()->place_id)->toBe($this->sakharova->id);
});
