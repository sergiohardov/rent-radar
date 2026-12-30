<?php

use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use Tests\Fakes\FakeDescriptionReader;

// Every condition is a button with its present value, and behind it there are only its own values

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
});

it('shows every condition with its present value', function () {
    $draft = ($this->startChange)();

    press("draft:conditions:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && $request->getRaw('text') === 'Що змінити? Натисніть умову або напишіть словами.'
            // nothing is changed yet, so there is nothing to save
            && buttonsIn($request) === [
                'Кімнати: 2' => "draft:condition:{$draft->id}:rooms",
                'Ціна: до 15 000 грн' => "draft:condition:{$draft->id}:price",
                'Поверх: будь-який' => "draft:condition:{$draft->id}:floor",
                'Площа: будь-яка' => "draft:condition:{$draft->id}:area",
                'Закрити' => "draft:cancel:{$draft->id}",
            ], 1);
});

it('says any value in short, as a long one does not fit on a button', function (array $conditions, string $rooms, string $price) {
    $this->search->update($conditions);
    $draft = ($this->startChange)();

    press("draft:conditions:{$draft->id}")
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

    press("draft:conditions:{$draft->id}")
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

    press("draft:conditions:{$draft->id}")->assertRaw(function ($request) use ($rows) {
        $keyboard = json_decode($request->getRaw('reply_markup'), true)['inline_keyboard'];

        return array_map(fn (array $row) => count($row), $keyboard) === $rows;
    }, 1);
})->with([
    'short' => [['floor_max' => 9], [2, 2, 1]],
    'long' => [['floor_min' => 2, 'floor_max' => 9, 'not_last_floor' => true], [2, 1, 1, 1]],
]);

it('offers only the values of the condition', function () {
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:rooms")
        ->assertRaw(fn ($request) => $request->getRaw('text') === 'Скільки кімнат?' && buttonsIn($request) === [
            '1' => "draft:set-rooms:{$draft->id}:1",
            '✓ 2' => "draft:set-rooms:{$draft->id}:2",
            '3' => "draft:set-rooms:{$draft->id}:3",
            '4+' => "draft:set-rooms:{$draft->id}:4+",
            'Будь-яка кількість' => "draft:set-rooms:{$draft->id}:any",
            '‹ Назад' => "draft:conditions:{$draft->id}",
        ], 1);

    press("draft:condition:{$draft->id}:price")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "До якої ціни?\n\nІншу суму просто напишіть, наприклад «до 17 500 грн»."
            && array_keys(buttonsIn($request)) === ['8 000', '10 000', '12 000', '✓ 15 000', '18 000', '20 000', '25 000', '30 000', '40 000', 'Без межі', '‹ Назад']
            && buttonsIn($request)['8 000'] === "draft:set-price:{$draft->id}:8000", 1);
});

it('offers prices in the currency of the search', function () {
    $this->search->update(['price_max' => null, 'price_currency' => Currency::Usd]);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:price")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '«до 450 $»')
            && array_keys(buttonsIn($request)) === ['200 $', '300 $', '400 $', '500 $', '600 $', '700 $', '800 $', '1 000 $', '1 500 $', '✓ Без межі', '‹ Назад'], 1);
    press("draft:set-price:{$draft->id}:400");

    expect($draft->refresh()->description)->priceMax->toBe(400)->currency->toBe(Currency::Usd);
});

it('puts together what is said of the floor on one screen', function () {
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:floor")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "Який поверх?\nЗараз: будь-який" && buttonsIn($request) === [
            'Не перший' => "draft:set-floor:{$draft->id}:not-first",
            'Не останній' => "draft:set-floor:{$draft->id}:not-last",
            'до 3' => "draft:set-floor:{$draft->id}:3",
            'до 5' => "draft:set-floor:{$draft->id}:5",
            'до 9' => "draft:set-floor:{$draft->id}:9",
            'до 10' => "draft:set-floor:{$draft->id}:10",
            'до 16' => "draft:set-floor:{$draft->id}:16",
            '✓ Будь-який' => "draft:set-floor:{$draft->id}:any",
            '‹ Назад' => "draft:conditions:{$draft->id}",
        ], 1);

    press("draft:set-floor:{$draft->id}:not-first");
    // the screen stays: the next press adds to this one
    press("draft:set-floor:{$draft->id}:9")
        ->assertRaw(fn ($request) => $request->getRaw('text') === "Який поверх?\nЗараз: до 9, не перший"
            && array_keys(buttonsIn($request)) === ['✓ Не перший', 'Не останній', 'до 3', 'до 5', '✓ до 9', 'до 10', 'до 16', 'Будь-який', '‹ Назад'], 1);

    press("draft:conditions:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Поверх: будь-який → до 9, не перший'), 1);
});

it('changes the floor', function (array $before, array $presses, array $after) {
    $columns = ['floor_min', 'floor_max', 'not_last_floor'];
    $this->search->update(array_combine($columns, $before));
    $draft = ($this->startChange)();

    foreach ($presses as $press) {
        press("draft:set-floor:{$draft->id}:{$press}");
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

    press("draft:set-floor:{$draft->id}:any")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), '• Поверх: до 9 → будь-який'), 1);
});

it('does not offer a highest floor below the lowest one', function () {
    $this->search->update(['floor_min' => 6]);
    $draft = ($this->startChange)();

    press("draft:condition:{$draft->id}:floor")
        ->assertRaw(fn ($request) => array_slice(array_keys(buttonsIn($request)), 2, 3) === ['до 9', 'до 10', 'до 16'], 1);
    press("draft:set-floor:{$draft->id}:3");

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

    press("draft:set-floor:{$draft->id}:not-first");

    expect($draft->refresh()->description)->toBeNull();
});

it('changes the area', function (array $before, string $press, array $after) {
    $this->search->update(array_combine(['area_min', 'area_max'], $before));
    $draft = ($this->startChange)();

    press("draft:set-area:{$draft->id}:{$press}")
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
            '30 м²' => "draft:set-area:{$draft->id}:30",
            '✓ 40 м²' => "draft:set-area:{$draft->id}:40",
            '50 м²' => "draft:set-area:{$draft->id}:50",
            'Будь-яка' => "draft:set-area:{$draft->id}:any",
            '‹ Назад' => "draft:conditions:{$draft->id}",
        ], 1);
});

it('goes back with the value and says what has changed, and the search waits for "save"', function () {
    $draft = ($this->startChange)();

    press("draft:set-price:{$draft->id}:18000");
    press("draft:set-rooms:{$draft->id}:any")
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
    press("draft:set-rooms:{$draft->id}:3");

    press("draft:set-rooms:{$draft->id}:2")
        ->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), 'Зміни')
            && array_key_last(buttonsIn($request)) === 'Закрити', 1);
});

it('names a change that was made in words and has no button', function () {
    $draft = ($this->startChange)();
    $draft->update(['description' => FakeDescriptionReader::description(
        priceMax: 15000, roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject,
    )]);

    press("draft:conditions:{$draft->id}")
        ->assertRaw(fn ($request) => str_ends_with($request->getRaw('text'), "<b>Зміни:</b>\n• Кімнати: 2 → 2, без євродвушок"), 1);
});

it('leaves the search as it was when the person cancels', function () {
    $draft = ($this->startChange)();
    press("draft:set-price:{$draft->id}:18000");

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
    press("draft:set-rooms:{$draft->id}:1")
        ->assertRaw(fn ($request) => ! str_contains($request->getRaw('text'), 'Зміни')
            && array_keys(buttonsIn($request)) === ['Кімнати: 1', 'Ціна: будь-яка', 'Поверх: будь-який', 'Площа: будь-яка', 'Зберегти', 'Скасувати'], 1);
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->only('rooms_min', 'rooms_max'))->toBe(['rooms_min' => 1, 'rooms_max' => 1]);
});

it('changes nothing by a button that is not there', function (string $button) {
    $draft = ($this->startChange)();

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Що змінити?') && isset(buttonsIn($request)['Закрити']), 1);

    expect($draft->refresh())->description->toBeNull()->text->toBe('Двушка в Одессе до 15к');
})->with([
    'the same rooms' => 'draft:set-rooms:%d:2',
    'made up rooms' => 'draft:set-rooms:%d:99',
    'a price that is not offered' => 'draft:set-price:%d:17',
    'not a price' => 'draft:set-price:%d:abc',
    'an area that is not offered' => 'draft:set-area:%d:41',
    'a condition that does not exist' => 'draft:condition:%d:garden',
]);

it('changes nothing by a floor that is not there', function (string $floor) {
    $draft = ($this->startChange)();

    press("draft:set-floor:{$draft->id}:{$floor}")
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
})->with(['draft:conditions:%d', 'draft:condition:%d:price', 'draft:set-rooms:%d:3', 'draft:set-price:%d:any', 'draft:set-floor:%d:9', 'draft:set-area:%d:40']);

it('does not let one person change the draft of another', function () {
    $draft = ($this->startChange)();
    User::factory()->create(['telegram_id' => 2]);

    press("draft:set-rooms:{$draft->id}:3", telegramId: 2)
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
