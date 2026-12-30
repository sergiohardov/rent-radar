<?php

use App\Enums\DraftStep;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use App\Telegram\SearchSummary;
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

it('says that it looks in the whole city when no place is named, and how to name one', function () {
    $hint = 'Місця ви не назвали, тож шукатиму по всьому місту.';

    ($this->describe)()->assertRaw(fn ($request) => str_contains($request->getRaw('text'), $hint)
        && str_contains($request->getRaw('text'), 'надіслати точку на карті'), 1);

    modelUnderstands(FakeDescriptionReader::description(places: [named('Сахарова')]));
    say('на Сахарова')->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), $hint), 1);
});

it('says that it looks in the whole city when it knows none of the named places', function (array $places, bool $isSaid) {
    ($this->describe)(...$places);
    // They are asked about one by one, and the person goes on without them
    while (SearchDraft::sole()->step() === DraftStep::Place) {
        $draft = SearchDraft::sole();
        $bot = press("draft:no-place:{$draft->id}:{$draft->version()}");
    }

    $bot->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Жодного з цих місць я не знаю, тож шукатиму по всьому місту.') === $isSaid
        && ! str_contains($request->getRaw('text'), 'Місця ви не назвали'), 1);
})->with([
    'none' => [[named('Сезамова'), named('Вигадана')], true],
    'one is known' => [[named('Сахарова'), named('Вигадана')], false],
    'only where not to live' => [[named('Вигадана', wanted: false)], false],
]);

describe('a district with others inside', function () {
    beforeEach(function () {
        $kyiv = cityWithFeed('Київ');
        foreach (['Печерськ', 'Чорна Гора', 'Звіринець', 'Липки'] as $name) {
            district($kyiv, $name);
        }
        // What is under "Де саме:"
        $this->shows = function (string $lines, MentionedPlace ...$places) {
            modelUnderstands(FakeDescriptionReader::description(cities: ['Київ'], places: $places));
            say('Двушка на Печерську')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Де саме:</b>\n{$lines}\n\n"), 1);
        };
    });

    it('is shown with them and with the words that drop one', function () {
        ($this->shows)("• Печерськ, разом із: Звіринець, Чорна Гора\n\nЯкщо якийсь із цих районів зайвий, напишіть, наприклад: «крім Чорна Гора».",
            named('Печерськ', kind: PlaceKind::District));
    });

    it('is shown without the one the person does not want', function () {
        ($this->shows)("• Печерськ, разом із: Звіринець\n• крім: Чорна Гора",
            named('Печерськ', kind: PlaceKind::District), named('Чорна Гора', wanted: false, kind: PlaceKind::District));
    });

    it('is told to the model without them: the person has not named them', function () {
        ($this->shows)('• Печерськ, разом із: Звіринець, Чорна Гора', named('Печерськ', kind: PlaceKind::District));

        expect(app(SearchSummary::class)->plain(SearchDraft::sole()->asSearch()))->toContain('• Печерськ')->not->toContain('Звіринець');
    });
});

it('keeps one place when the person has named it twice', function () {
    $this->sakharova->names()->create(['name' => 'вулиця Горького', 'normalized' => PlaceName::of('вулиця Горького')->normalized()]);

    ($this->describe)(named('Сахарова'), named('Горького'), named('Нафтовиків', wanted: false));
    $draft = SearchDraft::sole();
    press("draft:place:{$draft->id}:{$this->oil->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "<b>Де саме:</b>\n• вулиця Академіка Сахарова\n• крім: вулиця Нафтовиків\n\n"), 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->places->pluck('place_id')->all())->toBe([$this->sakharova->id, $this->oil->id]);
});

it('keeps both when the person wants to live there and near it', function () {
    ($this->describe)(named('Сахарова'), new MentionedPlace('Сахарова', null, true, PlaceKind::Street, radius: 500))
        ->assertRaw(fn ($request) => substr_count($request->getRaw('text'), 'вулиця Академіка Сахарова') === 2, 1);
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

it('says how to name one of many places', function (string $mention, PlaceKind $kind, array $names, string $example) {
    foreach ($names as $name) {
        street($this->odesa, $name)->update(['kind' => $kind]);
    }

    ($this->describe)(named($mention, kind: $kind))->assertRaw(fn ($request) => $request->getRaw('text') === <<<TEXT
        За назвою «{$mention}» є кілька місць, показую перші 5. Оберіть потрібне.

        Якщо його тут немає, напишіть назву повністю, наприклад «{$example}».
        TEXT && count(buttonsIn($request)) === 7, 1);
})->with([
    'they have numbers' => ['Жемчужина', PlaceKind::Complex, ['ЖК Сорок перша перлина', 'ЖК 21 Перлина', 'ЖК Восьма перлина', 'ЖК П\'ята перлина', 'ЖК Дев\'ята перлина', 'ЖК Шоста перлина'], '21 Жемчужина'],
    'they have not' => ['Морська', PlaceKind::Street, ['Морська вулиця', 'Морська площа', 'Морська дорога', 'Морська алея', 'Морська лінія', 'Морська набережна'], 'Морська алея'],
]);

it('asks when the name is only alike', function () {
    ($this->describe)(named('Нефтовиків'))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Місця «Нефтовиків» у місті Одеса я не знаю. Можливо, ви мали на увазі')
            // a street goes before a lane
            && array_keys(buttonsIn($request)) === ['вулиця Нафтовиків', 'провулок Нафтовиків', 'Не враховувати це місце', 'Скасувати'], 1);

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
            && array_keys(buttonsIn($request)) === ['Не враховувати це місце', 'Скасувати'], 1);

    $reader = modelUnderstands(FakeDescriptionReader::description(places: [named('Сахарова')]));
    say('Сахарова')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• вулиця Академіка Сахарова'), 1);

    // the model learns which place the answer is about
    expect($reader->texts)->toBe(["Двушка в Одессе на этих улицах\nМісце «Сезам <b>»: Сахарова"]);
});

it('skips only the place the button was under', function () {
    ($this->describe)(named('Сезам'), named('Нарнія'));
    $draft = SearchDraft::sole();
    $button = "draft:no-place:{$draft->id}:{$draft->version()}";

    press($button);
    // now the bot asks about the other one
    press($button)->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Не знаю місця «Нарнія»'), 1);
});

it('takes a point instead of a place it does not know', function () {
    ($this->describe)(named('Сезам'), named('Сахарова'))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'надішліть точку на карті'), 1);

    say(['location' => ['latitude' => 46.4825, 'longitude' => 30.7233]])
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "• вулиця Академіка Сахарова\n• точка на карті, до 1 км навколо")
            && ! str_contains($request->getRaw('text'), 'Сезам'));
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
    say('до 17')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), "<b>Зміни:</b>\n• Ціна: будь-яка → до 17 000 грн\n\n<b>Зрозумів так</b>")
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
            && array_keys(buttonsIn($request)) === ['вулиця Академіка Сахарова', 'Не враховувати це місце', 'Скасувати'], 1);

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
