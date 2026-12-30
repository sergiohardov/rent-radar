<?php

use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\MentionedPlace;
use Tests\Fakes\FakeDescriptionReader;

// The button "change by hand". Every condition is a button with its present value, and behind it there are only its own values

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->odesa->feeds()->update(['baseline_at' => now()]);
    $this->search = Search::factory()->for($this->user)->for($this->odesa)->create([
        'text' => 'Двушка в Одессе до 15к', 'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2,
    ]);
    // Nothing here may ask the model: this one fails at once
    $this->reader = modelUnderstands();
    $this->startChange = function (): SearchDraft {
        press("search:change:{$this->search->id}");

        return SearchDraft::sole();
    };
    // Places of the directory, and the search looks in them
    $this->looksIn = function (string ...$names): array {
        return array_map(function (string $name) {
            $place = Place::factory()->for($this->odesa)->create(['name' => $name, 'kind' => PlaceKind::District]);
            $this->search->places()->create(['place_id' => $place->id, 'kind' => PlaceKind::District, 'mention' => $name, 'wanted' => true]);

            return $place;
        }, $names);
    };
    $this->wants = fn (string $wish, bool $required) => $this->search->wishes()->create([
        'criterion_id' => Criterion::factory()->create(['question' => "Чи є в оголошенні: {$wish}?"])->id,
        'wish' => $wish, 'expected' => Answer::Yes, 'required' => $required,
    ]);
});

it('shows every condition with its present value', function () {
    press("search:change:{$this->search->id}")
        ->assertRaw(fn ($request) => buttonsIn($request)['Змінити вручну'] === 'draft:edit:'.SearchDraft::sole()->id, 1);
    $draft = SearchDraft::sole();

    press("draft:edit:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && $request->getRaw('text') === 'Що змінити? Натисніть умову або напишіть словами.'
            // nothing is changed yet, so there is nothing to save
            && buttonsIn($request) === [
                'Кімнати: 2' => "draft:condition:{$draft->id}:rooms",
                'Ціна: до 15 000 грн' => "draft:condition:{$draft->id}:price",
                'Поверх: будь-який' => "draft:condition:{$draft->id}:floor",
                'Площа: будь-яка' => "draft:condition:{$draft->id}:area",
                'Місто: Одеса' => "draft:condition:{$draft->id}:city",
                'Місця: усе місто' => "draft:condition:{$draft->id}:places",
                'Побажання: немає' => "draft:condition:{$draft->id}:wishes",
                'Закрити' => "draft:cancel:{$draft->id}",
            ], 1);
});

it('says any value in short, as a long one does not fit on a button', function (array $conditions, string $rooms, string $price) {
    $this->search->update($conditions);
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => array_slice(array_keys(buttonsIn($request)), 0, 2) === [$rooms, $price], 1);
})->with([
    'no limits' => [['rooms_min' => null, 'rooms_max' => null, 'price_max' => null], 'Кімнати: усі', 'Ціна: будь-яка'],
    'a range' => [['rooms_min' => 1, 'rooms_max' => 2], 'Кімнати: 1-2', 'Ціна: до 15 000 грн'],
    'from' => [['rooms_min' => 4, 'rooms_max' => null], 'Кімнати: від 4', 'Ціна: до 15 000 грн'],
    'up to, in dollars' => [['rooms_min' => null, 'rooms_max' => 3, 'price_max' => 400, 'price_currency' => Currency::Usd], 'Кімнати: до 3', 'Ціна: до 400 $'],
]);

it('says the floor and the area in short', function (array $conditions, string $floor, string $area) {
    $this->search->update($conditions);
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => array_slice(array_keys(buttonsIn($request)), 2, 2) === [$floor, $area], 1);
})->with([
    'up to, from' => [['floor_max' => 9, 'area_min' => 40], 'Поверх: до 9', 'Площа: від 40 м²'],
    'all about the floor' => [['floor_min' => 2, 'floor_max' => 9, 'not_last_floor' => true, 'area_max' => 60], 'Поверх: до 9, не перший, не останній', 'Площа: до 60 м²'],
    'not the first' => [['floor_min' => 2, 'area_min' => 40, 'area_max' => 60], 'Поверх: не перший', 'Площа: 40-60 м²'],
    // these come only in words
    'from the fourth' => [['floor_min' => 4], 'Поверх: від 4', 'Площа: будь-яка'],
    'a range' => [['floor_min' => 4, 'floor_max' => 9, 'area_min' => 50, 'area_max' => 50], 'Поверх: 4-9', 'Площа: 50 м²'],
    'one floor' => [['floor_min' => 5, 'floor_max' => 5], 'Поверх: 5', 'Площа: будь-яка'],
]);

it('gives a long value a row of its own, as Telegram cuts it', function (array $conditions, array $rows) {
    $this->search->update($conditions);
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")->assertRaw(function ($request) use ($rows) {
        $keyboard = json_decode($request->getRaw('reply_markup'), true)['inline_keyboard'];

        return array_map(fn (array $row) => count($row), $keyboard) === $rows;
    }, 1);
})->with([
    'short' => [['floor_max' => 9], [2, 2, 2, 1, 1]],
    'long' => [['floor_min' => 2, 'floor_max' => 9, 'not_last_floor' => true], [2, 1, 1, 2, 1, 1]],
]);

it('offers only the values of the condition', function () {
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:rooms")
        ->assertRaw(fn ($request) => $request->getRaw('text') === 'Скільки кімнат?' && buttonsIn($request) === [
            '1' => "draft:rooms:{$draft->id}:1",
            '✓ 2' => "draft:rooms:{$draft->id}:2",
            '3' => "draft:rooms:{$draft->id}:3",
            '4+' => "draft:rooms:{$draft->id}:4+",
            'Будь-яка кількість' => "draft:rooms:{$draft->id}:any",
            '‹ Назад' => "draft:edit:{$draft->id}",
        ], 1);

    press("draft:condition:{$draft->id}:price")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "До якої ціни?\n\nІншу суму просто напишіть, наприклад «до 17 500 грн»."
            && array_keys(buttonsIn($request)) === ['8 000', '10 000', '12 000', '✓ 15 000', '18 000', '20 000', '25 000', '30 000', '40 000', 'Без межі', '‹ Назад']
            && buttonsIn($request)['8 000'] === "draft:price:{$draft->id}:8000", 1);
});

it('offers prices in the currency of the search', function () {
    $this->search->update(['price_max' => null, 'price_currency' => Currency::Usd]);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:price")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '«до 450 $»')
            && array_keys(buttonsIn($request)) === ['200 $', '300 $', '400 $', '500 $', '600 $', '700 $', '800 $', '1 000 $', '1 500 $', '✓ Без межі', '‹ Назад'], 1);
    press("draft:price:{$draft->id}:400");

    expect($draft->refresh()->description)->priceMax->toBe(400)->currency->toBe(Currency::Usd);
});

it('puts together what is said of the floor on one screen', function () {
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:floor")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "Який поверх?\nЗараз: будь-який" && buttonsIn($request) === [
            'Не перший' => "draft:floor:{$draft->id}:not-first",
            'Не останній' => "draft:floor:{$draft->id}:not-last",
            'до 3' => "draft:floor:{$draft->id}:3",
            'до 5' => "draft:floor:{$draft->id}:5",
            'до 9' => "draft:floor:{$draft->id}:9",
            'до 10' => "draft:floor:{$draft->id}:10",
            'до 16' => "draft:floor:{$draft->id}:16",
            '✓ Будь-який' => "draft:floor:{$draft->id}:any",
            '‹ Назад' => "draft:edit:{$draft->id}",
        ], 1);

    press("draft:floor:{$draft->id}:not-first");
    // the screen stays: the next press adds to this one
    press("draft:floor:{$draft->id}:9")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "Який поверх?\nЗараз: до 9, не перший"
            && array_keys(buttonsIn($request)) === ['✓ Не перший', 'Не останній', 'до 3', 'до 5', '✓ до 9', 'до 10', 'до 16', 'Будь-який', '‹ Назад'], 1);

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Поверх: будь-який → до 9, не перший'), 1);
});

it('changes the floor', function (array $before, array $presses, array $after) {
    $columns = ['floor_min', 'floor_max', 'not_last_floor'];
    $this->search->update(array_combine($columns, $before));
    $draft = ($this->startChange)();

    foreach ($presses as $press) {
        press("draft:floor:{$draft->id}:{$press}");
    }
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(array_values($this->search->refresh()->only($columns)))->toBe($after);
})->with([
    'not the first' => [[null, null, false], ['not-first'], [2, null, false]],
    'the first again' => [[2, 9, false], ['not-first'], [null, 9, false]],
    'not the last' => [[null, 9, false], ['not-last'], [null, 9, true]],
    'the last again' => [[2, 9, true], ['not-last'], [2, 9, false]],
    'the highest one' => [[null, null, false], ['9'], [null, 9, false]],
    'another highest one' => [[2, 9, true], ['16'], [2, 16, true]],
    'without the highest one, by a second press' => [[2, 9, false], ['9'], [2, null, false]],
    'any' => [[2, 9, true], ['any'], [null, null, false]],
]);

it('goes back from the floor when any will do', function () {
    $this->search->update(['floor_max' => 9]);
    $draft = ($this->startChange)();

    press("draft:floor:{$draft->id}:any")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Поверх: до 9 → будь-який'), 1);
});

it('does not offer a highest floor below the lowest one', function () {
    $this->search->update(['floor_min' => 6]);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:floor")
        ->assertRaw(fn ($request) => array_slice(array_keys(buttonsIn($request)), 2, 3) === ['до 9', 'до 10', 'до 16'], 1);
    press("draft:floor:{$draft->id}:3");

    expect($draft->refresh()->description)->toBeNull();
});

it('leaves out a row with nothing to offer, as Telegram refuses an empty one', function (array $conditions, string $screen) {
    $this->search->update($conditions);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:{$screen}")
        ->assertRaw(fn ($request) => ! in_array([], json_decode($request->getRaw('reply_markup'), true)['inline_keyboard'], true), 1);
})->with([
    'from the 20th floor' => [['floor_min' => 20], 'floor'],
    'a room of 20 metres' => [['area_max' => 20], 'area'],
]);

it('does not leave a search without any floor', function () {
    $this->search->update(['floor_max' => 1]);
    $draft = ($this->startChange)();

    press("draft:floor:{$draft->id}:not-first");

    expect($draft->refresh()->description)->toBeNull();
});

it('changes the area', function (array $before, string $press, array $after) {
    $this->search->update(array_combine(['area_min', 'area_max'], $before));
    $draft = ($this->startChange)();

    press("draft:area:{$draft->id}:{$press}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Що змінити?'), 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(array_values($this->search->refresh()->only('area_min', 'area_max')))->toBe($after);
})->with([
    'from no limit' => [[null, null], '40', [40, null]],
    // the largest one came in words
    'the largest one stays' => [[null, 70], '50', [50, 70]],
    'any' => [[45, 70], 'any', [null, null]],
]);

it('offers the smallest areas that leave something to look for', function () {
    $this->search->update(['area_min' => 40, 'area_max' => 55]);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:area")
        ->assertRaw(fn ($request) => $request->getRaw('text') === 'Від якої площі?' && buttonsIn($request) === [
            '30 м²' => "draft:area:{$draft->id}:30",
            '✓ 40 м²' => "draft:area:{$draft->id}:40",
            '50 м²' => "draft:area:{$draft->id}:50",
            'Будь-яка' => "draft:area:{$draft->id}:any",
            '‹ Назад' => "draft:edit:{$draft->id}",
        ], 1);
});

it('goes back with the value and says what has changed, and the search waits for "save"', function () {
    $draft = ($this->startChange)();

    press("draft:price:{$draft->id}:18000");
    press("draft:rooms:{$draft->id}:any")
        ->assertRaw(fn ($request) => $request->getRaw('text') === <<<'TEXT'
            Що змінити? Натисніть умову або напишіть словами.

            <b>Зміни:</b>
            • Кімнати: 2 → усі
            • Ціна: до 15 000 грн → до 18 000 грн
            TEXT
            && buttonsIn($request) === [
                'Кімнати: усі' => "draft:condition:{$draft->id}:rooms",
                'Ціна: до 18 000 грн' => "draft:condition:{$draft->id}:price",
                'Поверх: будь-який' => "draft:condition:{$draft->id}:floor",
                'Площа: будь-яка' => "draft:condition:{$draft->id}:area",
                'Місто: Одеса' => "draft:condition:{$draft->id}:city",
                'Місця: усе місто' => "draft:condition:{$draft->id}:places",
                'Побажання: немає' => "draft:condition:{$draft->id}:wishes",
                'Зберегти' => "draft:confirm:{$draft->id}:{$draft->fresh()->version()}",
                'Скасувати' => "draft:cancel:{$draft->id}",
            ], 1);
    expect($this->search->refresh()->price_max)->toBe(15000);

    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect($this->search->refresh()->only('rooms_min', 'rooms_max', 'price_max'))
        ->toBe(['rooms_min' => null, 'rooms_max' => null, 'price_max' => 18000])
        // the model will read it with the next correction in words
        ->and($this->search->text)->toBe("Двушка в Одессе до 15к\nВиправлення: Ціна: до 18 000 грн\nВиправлення: Кімнати: будь-яка кількість")
        ->and($this->reader->texts)->toBe([]);
});

it('has nothing to save when the person has put the old value back', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");

    press("draft:rooms:{$draft->id}:2")
        ->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), 'Зміни')
            && array_key_last(buttonsIn($request)) === 'Закрити', 1);
});

it('names a change that was made in words and has no button', function () {
    $draft = ($this->startChange)();
    $draft->update(['description' => FakeDescriptionReader::description(
        priceMax: 15000, roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject,
    )]);

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "<b>Зміни:</b>\n• Кімнати: 2 → 2, без євродвушок"), 1);
});

it('does not save by an old button what the person has not seen there', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");
    $old = $draft->refresh()->version();
    press("draft:price:{$draft->id}:18000");

    press("draft:confirm:{$draft->id}:{$old}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 18 000 грн'), 1);

    expect($this->search->refresh()->rooms_min)->toBe(2);
});

it('tells the model about the change at the next correction in words', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");
    $reader = modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, roomsMin: 3, roomsMax: 3));

    say('до 17');

    expect($reader->texts)->toBe(["Двушка в Одессе до 15к\nВиправлення: Кімнати: 3\nВиправлення: до 17"]);
});

it('leaves the search as it was when the person cancels', function () {
    $draft = ($this->startChange)();
    press("draft:price:{$draft->id}:18000");

    press("draft:cancel:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 15 000 грн'), 1);

    expect(SearchDraft::count())->toBe(0)->and($this->search->refresh()->price_max)->toBe(15000);
});

it('changes a new search before it is created', function () {
    $this->search->delete();
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка в Одессе', 'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2),
    ]);

    // there is no old value to compare with, and a new search can be saved at once
    press("draft:rooms:{$draft->id}:1")
        ->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), 'Зміни')
            && array_keys(buttonsIn($request)) === ['Кімнати: 1', 'Ціна: будь-яка', 'Поверх: будь-який', 'Площа: будь-яка', 'Місто: Одеса', 'Місця: усе місто', 'Побажання: немає', 'Зберегти', 'Скасувати'], 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->only('rooms_min', 'rooms_max'))->toBe(['rooms_min' => 1, 'rooms_max' => 1]);
});

it('changes nothing by a button that is not there', function (string $button) {
    $draft = ($this->startChange)();

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Що змінити?') && isset(buttonsIn($request)['Закрити']), 1);

    expect($draft->refresh())->description->toBeNull()->text->toBe('Двушка в Одессе до 15к');
})->with([
    'the same rooms' => 'draft:rooms:%d:2',
    'made up rooms' => 'draft:rooms:%d:99',
    'a price that is not offered' => 'draft:price:%d:17',
    'not a price' => 'draft:price:%d:abc',
    'an area that is not offered' => 'draft:area:%d:41',
    'a condition that does not exist' => 'draft:condition:%d:garden',
]);

it('changes nothing by a floor that is not there', function (string $floor) {
    $draft = ($this->startChange)();

    press("draft:floor:{$draft->id}:{$floor}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Який поверх?'), 1);

    expect($draft->refresh()->description)->toBeNull();
})->with(['7', 'abc']);

it('shows the present step when the button is under an old message', function (string $button) {
    // The bot has asked for the city since then
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка', 'description' => FakeDescriptionReader::description(cities: []),
    ]);

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У якому місті шукати?'), 1);
    expect($draft->refresh()->text)->toBe('Двушка');
})->with(['draft:edit:%d', 'draft:condition:%d:price', 'draft:rooms:%d:3', 'draft:price:%d:any', 'draft:floor:%d:9', 'draft:area:%d:40', 'draft:to-city:%d:1', 'draft:drop-place:%d:abc:0', 'draft:wish:%d:abc:0', 'draft:set-wish:%d:abc:0:removed']);

it('does not let one person change the draft of another', function () {
    $draft = ($this->startChange)();
    User::factory()->create(['telegram_id' => 2]);

    press("draft:rooms:{$draft->id}:3", telegramId: 2)
        ->assertReply('answerCallbackQuery', ['text' => 'Цього опису вже немає'], 0);

    expect($draft->refresh()->description)->toBeNull();
});

it('keeps cards waiting while the person presses the buttons', function () {
    $draft = ($this->startChange)();

    $this->travel(4)->minutes();
    press("draft:condition:{$draft->id}:price");
    $this->travel(4)->minutes();

    expect($this->user->isBusyWithSearch())->toBeTrue();
});

describe('the places', function () {
    it('names them on the button', function (array $places, string $button) {
        ($this->looksIn)(...$places);
        $draft = ($this->startChange)();

        press("draft:edit:{$draft->id}")
            ->assertRaw(fn ($request) => isset(buttonsIn($request)[$button]), 1);
    })->with([
        'one' => [['Аркадія'], 'Місця: Аркадія'],
        'two' => [['Аркадія', 'Таїрова'], 'Місця: Аркадія, Таїрова'],
        // Telegram would cut it in the middle of a name
        'many' => [['Аркадія', 'Таїрова', 'Великий Фонтан', 'Селище Котовського'], 'Місця: Аркадія і ще 3'],
    ]);

    it('offers to remove each of them and says how to add one', function () {
        ($this->looksIn)('Аркадія');
        $park = Place::factory()->for($this->odesa)->create(['name' => 'Парк Перемоги', 'kind' => PlaceKind::Landmark]);
        $this->search->places()->create(['place_id' => $park->id, 'kind' => PlaceKind::Landmark, 'mention' => 'Парк Перемоги', 'wanted' => true, 'radius' => 1000]);
        $this->search->places()->create(['kind' => PlaceKind::Street, 'mention' => 'Нова & Стара', 'wanted' => false]);
        $draft = ($this->startChange)();

        press("draft:condition:{$draft->id}:places")
            ->assertRaw(fn ($request) => $request->getRaw('text') === "Де саме шукати?\n\nЩоб додати місце, напишіть район, вулицю чи ЖК або надішліть точку на карті: скріпка, потім «Геопозиція»."
                && buttonsIn($request) === [
                    'Прибрати: Аркадія' => "draft:drop-place:{$draft->id}:{$draft->version()}:0",
                    'Прибрати: Парк Перемоги, до 1 км навколо' => "draft:drop-place:{$draft->id}:{$draft->version()}:1",
                    'Прибрати: крім Нова & Стара' => "draft:drop-place:{$draft->id}:{$draft->version()}:2",
                    '‹ Назад' => "draft:edit:{$draft->id}",
                ], 1);
    });

    it('removes one and tells the model, or it would come back with the next words', function () {
        [, $tairova] = ($this->looksIn)('Аркадія', 'Таїрова');
        $draft = ($this->startChange)();

        press("draft:drop-place:{$draft->id}:{$draft->version()}:0")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "<b>Зміни:</b>\n• Місця: Аркадія, Таїрова → Таїрова")
                && isset(buttonsIn($request)['Місця: Таїрова']), 1);
        expect($draft->refresh()->text)->toBe("Двушка в Одессе до 15к\nВиправлення: прибрати місця: «Аркадія»")
            ->and($this->search->refresh()->places)->toHaveCount(2);

        press("draft:confirm:{$draft->id}:{$draft->version()}");

        expect($this->search->refresh()->places->pluck('place_id')->all())->toBe([$tairova->id]);
    });

    it('looks in the whole city without the last one', function () {
        ($this->looksIn)('Аркадія');
        $draft = ($this->startChange)();

        press("draft:drop-place:{$draft->id}:{$draft->version()}:0")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), '• Місця: Аркадія → усе місто'), 1);
    });

    it('removes a place under all the names the person has used', function () {
        [$kotovskogo] = ($this->looksIn)('Селище Котовського');
        $place = fn (string $mention) => (new MentionedPlace($mention, null, true))->settled($kotovskogo->id);
        $draft = ($this->startChange)();
        $draft->update(['description' => FakeDescriptionReader::description(places: [$place('Поскот'), $place('посёлок Котовского')])]);

        press("draft:condition:{$draft->id}:places")
            ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Прибрати: Селище Котовського (Поскот)', '‹ Назад'], 1);
        press("draft:drop-place:{$draft->id}:{$draft->version()}:0");

        expect($draft->refresh()->description->places)->toBe([])
            ->and($draft->text)->toEndWith('Виправлення: прибрати місця: «Поскот», «посёлок Котовского»');
    });

    it('does not remove another place by an old button', function () {
        ($this->looksIn)('Аркадія', 'Таїрова');
        $draft = ($this->startChange)();
        $old = $draft->version();
        press("draft:drop-place:{$draft->id}:{$old}:0");

        // the second quick press: "Таїрова" is the first one now
        press("draft:drop-place:{$draft->id}:{$old}:0");
        press("draft:drop-place:{$draft->id}:{$draft->refresh()->version()}:7");

        expect($draft->refresh()->description->places)->toHaveCount(1);
    });

    it('does not take the words of the person for markup', function () {
        $this->search->places()->create(['kind' => PlaceKind::Street, 'mention' => '<b>Нова', 'wanted' => true]);
        $draft = ($this->startChange)();

        press("draft:drop-place:{$draft->id}:{$draft->version()}:0")
            ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Місця: &lt;b&gt;Нова → усе місто'), 1);
    });
});

describe('the city', function () {
    beforeEach(function () {
        $this->kyiv = cityWithFeed('Київ');
        // the bot does not search there yet
        City::factory()->create(['name' => 'Львів']);
    });

    it('offers the cities and warns about the places', function () {
        $draft = ($this->startChange)();
        press("draft:condition:{$draft->id}:city")
            ->assertRaw(fn ($request) => $request->getRaw('text') === "У якому місті шукати?\n\nІнше місто просто напишіть."
                && buttonsIn($request) === [
                    'Київ' => "draft:to-city:{$draft->id}:{$this->kyiv->id}",
                    '✓ Одеса' => "draft:to-city:{$draft->id}:{$this->odesa->id}",
                    '‹ Назад' => "draft:edit:{$draft->id}",
                ], 1);

        ($this->looksIn)('Аркадія');
        press("draft:condition:{$draft->id}:city")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), 'Якщо обрати інше місто, місця з пошуку зникнуть.'), 1);
    });

    it('changes it and leaves the places behind', function () {
        ($this->looksIn)('Аркадія');
        $draft = ($this->startChange)();

        press("draft:to-city:{$draft->id}:{$this->kyiv->id}")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "• Місто: Одеса → Київ\n• Місця: Аркадія → усе місто"), 1);
        expect($draft->refresh()->text)->toBe("Двушка в Одессе до 15к\nВиправлення: Місто: Київ\nВиправлення: прибрати місця: «Аркадія»")
            ->and($this->search->refresh()->city_id)->toBe($this->odesa->id);

        press("draft:confirm:{$draft->id}:{$draft->version()}");
        expect($this->search->refresh()->city_id)->toBe($this->kyiv->id)
            ->and($this->search->price_max)->toBe(15000)
            ->and($this->search->places)->toHaveCount(0);
    });

    it('changes nothing by a city that is not offered', function (string $city) {
        ($this->looksIn)('Аркадія');
        $draft = ($this->startChange)();
        $id = ['the same' => $this->odesa->id, 'closed' => City::firstWhere('name', 'Львів')->id, 'made up' => 999][$city];

        press("draft:to-city:{$draft->id}:{$id}");

        expect($draft->refresh())->description->toBeNull()->city_id->toBe($this->odesa->id);
    })->with(['the same', 'closed', 'made up']);
});

describe('the wishes', function () {
    it('counts them on the button and names each with what it means', function () {
        ($this->wants)('Можна з котом', required: true);
        ($this->wants)('Посудомийна машина', required: false);
        $draft = ($this->startChange)();

        press("draft:edit:{$draft->id}")
            ->assertRaw(fn ($request) => isset(buttonsIn($request)['Побажання: 2']), 1);
        press("draft:condition:{$draft->id}:wishes")
            ->assertRaw(fn ($request) => $request->getRaw('text') === "Які побажання змінити?\n\nНове побажання просто напишіть."
                && buttonsIn($request) === [
                    "Можна з котом · обов'язково" => "draft:wish:{$draft->id}:{$draft->version()}:0",
                    'Посудомийна машина · бажано' => "draft:wish:{$draft->id}:{$draft->version()}:1",
                    '‹ Назад' => "draft:edit:{$draft->id}",
                ], 1);
    });

    it('says how to add the first one', function () {
        $draft = ($this->startChange)();

        press("draft:condition:{$draft->id}:wishes")
            ->assertRaw(fn ($request) => $request->getRaw('text') === "Побажань поки немає.\n\nЩоб додати, просто напишіть, наприклад «бажано з балконом»."
                && array_keys(buttonsIn($request)) === ['‹ Назад'], 1);
    });

    it('cuts a long name itself, or Telegram would cut what the wish means', function () {
        ($this->wants)('Є опалення під час відключень світла', required: true);
        $draft = ($this->startChange)();

        press("draft:condition:{$draft->id}:wishes")
            ->assertRaw(fn ($request) => array_key_first(buttonsIn($request)) === "Є опалення під час відклю… · обов'язково", 1);
        // there is room for all of it in the message
        press("draft:wish:{$draft->id}:{$draft->version()}:0")
            ->assertRaw(fn ($request) => $request->getRaw('text') === 'Є опалення під час відключень світла', 1);
    });

    it('offers what to do with one of them', function () {
        ($this->wants)('Можна з котом', required: true);
        ($this->wants)('Посудомийна <машина>', required: false);
        $draft = ($this->startChange)();
        $action = "draft:set-wish:{$draft->id}:{$draft->version()}:1";

        press("draft:wish:{$draft->id}:{$draft->version()}:1")
            ->assertRaw(fn ($request) => $request->getRaw('text') === 'Посудомийна &lt;машина&gt;' && buttonsIn($request) === [
                "Обов'язково" => "{$action}:required",
                '✓ Бажано' => "{$action}:optional",
                'Прибрати' => "{$action}:removed",
                '‹ Назад' => "draft:condition:{$draft->id}:wishes",
            ], 1);
    });

    it('changes how much it matters and tells the model', function (bool $was, string $press, bool $now, string $change, string $line) {
        ($this->wants)('Можна з котом', $was);
        ($this->wants)('Посудомийна машина', required: false);
        $draft = ($this->startChange)();

        // back to the wishes: the next one may be changed too
        press("draft:set-wish:{$draft->id}:{$draft->version()}:0:{$press}")
            ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Які побажання змінити?'), 1);
        press("draft:edit:{$draft->id}")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "<b>Зміни:</b>\n• {$change}"), 1);
        expect($draft->refresh()->text)->toBe("Двушка в Одессе до 15к\nВиправлення: {$line}")
            ->and($this->search->wishes()->orderBy('id')->pluck('required')->all())->toBe([$was, false]);

        press("draft:confirm:{$draft->id}:{$draft->version()}");

        expect($this->search->wishes()->orderBy('id')->pluck('required', 'wish')->all())
            ->toBe(['Можна з котом' => $now, 'Посудомийна машина' => false])
            ->and($this->reader->texts)->toBe([]);
    })->with([
        'optional' => [true, 'optional', false, "Можна з котом: обов'язково → бажано", "побажання «Можна з котом» бажане, не обов'язкове"],
        'required' => [false, 'required', true, "Можна з котом: бажано → обов'язково", "побажання «Можна з котом» обов'язкове"],
    ]);

    it('removes one and tells the model, or it would come back with the next words', function () {
        ($this->wants)('Можна з котом', required: true);
        ($this->wants)('Посудомийна машина', required: false);
        $draft = ($this->startChange)();

        press("draft:set-wish:{$draft->id}:{$draft->version()}:0:removed")
            ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Посудомийна машина · бажано', '‹ Назад'], 1);
        press("draft:edit:{$draft->id}")
            ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "<b>Зміни:</b>\n• Можна з котом: прибрано")
                && isset(buttonsIn($request)['Побажання: 1']), 1);
        expect($draft->refresh()->text)->toBe("Двушка в Одессе до 15к\nВиправлення: прибрати побажання «Можна з котом»");

        press("draft:confirm:{$draft->id}:{$draft->version()}");

        expect($this->search->wishes()->pluck('wish')->all())->toBe(['Посудомийна машина']);
    });

    it('keeps one line in the text for a wish pressed many times', function () {
        ($this->wants)('Можна з котом', required: true);
        ($this->wants)('Посудомийна машина', required: false);
        $draft = ($this->startChange)();

        foreach (['0:optional', '0:required', '1:required', '0:optional', '0:removed'] as $press) {
            press("draft:set-wish:{$draft->id}:{$draft->refresh()->version()}:{$press}");
        }

        expect($draft->refresh()->text)->toBe(<<<'TEXT'
            Двушка в Одессе до 15к
            Виправлення: побажання «Посудомийна машина» обов'язкове
            Виправлення: прибрати побажання «Можна з котом»
            TEXT);
    });

    it('has nothing to save when the wish is as it was', function () {
        ($this->wants)('Можна з котом', required: true);
        $draft = ($this->startChange)();
        press("draft:set-wish:{$draft->id}:{$draft->version()}:0:optional");
        press("draft:set-wish:{$draft->id}:{$draft->refresh()->version()}:0:required");

        press("draft:edit:{$draft->id}")
            ->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), 'Зміни')
                && array_key_last(buttonsIn($request)) === 'Закрити', 1);
    });

    it('names the wishes that were changed in words', function () {
        $furniture = ($this->wants)('З меблями', required: true)->criterion;
        $draft = ($this->startChange)();
        $draft->update(['description' => FakeDescriptionReader::description(priceMax: 15000, roomsMin: 2, roomsMax: 2, wishes: [
            // the same question, but another answer is wanted
            new DescribedWish('Без меблів', $furniture->id, $furniture->question, Answer::No, required: true),
            new DescribedWish('Є <балкон>', null, 'Чи є балкон?', Answer::Yes, required: false),
        ])]);

        press("draft:edit:{$draft->id}")->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), <<<'TEXT'
            <b>Зміни:</b>
            • З меблями: прибрано
            • Без меблів: додано, обов'язково
            • Є &lt;балкон&gt;: додано, бажано
            TEXT), 1);
    });

    it('does not touch another wish by an old button', function () {
        ($this->wants)('Можна з котом', required: true);
        ($this->wants)('Посудомийна машина', required: false);
        $draft = ($this->startChange)();
        $old = $draft->version();
        press("draft:set-wish:{$draft->id}:{$old}:0:removed");

        // the dishwasher is the first one now
        press("draft:set-wish:{$draft->id}:{$old}:0:removed");
        press("draft:wish:{$draft->id}:{$old}:0")
            ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Які побажання змінити?'), 1);

        expect($draft->refresh()->description->wishes)->toHaveCount(1);
    });

    it('changes nothing by a button that is not there', function (string $press) {
        ($this->wants)('Можна з котом', required: true);
        $draft = ($this->startChange)();

        press("draft:set-wish:{$draft->id}:{$draft->version()}:{$press}")
            ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Які побажання змінити?'), 1);
        press("draft:wish:{$draft->id}:{$draft->version()}:7")
            ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Які побажання змінити?'), 1);

        expect($draft->refresh())->description->toBeNull()->text->toBe('Двушка в Одессе до 15к');
    })->with(['the same' => '0:required', 'made up' => '0:maybe', 'no such wish' => '7:removed']);
});
