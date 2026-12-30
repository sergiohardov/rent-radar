<?php

use App\Enums\Currency;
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

it('goes back with the value and says what has changed, and the search waits for "save"', function () {
    $draft = ($this->startChange)();

    press("draft:set-price:{$draft->id}:18000");
    press("draft:set-rooms:{$draft->id}:any")
        ->assertRaw(fn ($request) => $request->getRaw('text') === <<<'TEXT'
            Що змінити? Натисніть умову або напишіть словами.

            <b>Зміни:</b>
            • Кімнати: 2 → будь-яка кількість
            • Ціна: до 15 000 грн → до 18 000 грн
            TEXT
            && buttonsIn($request) === [
                'Кімнати: усі' => "draft:condition:{$draft->id}:rooms",
                'Ціна: до 18 000 грн' => "draft:condition:{$draft->id}:price",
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
            && array_keys(buttonsIn($request)) === ['Кімнати: 1', 'Ціна: будь-яка', 'Зберегти', 'Скасувати'], 1);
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
    'a condition that does not exist' => 'draft:condition:%d:garden',
]);

it('shows the present step when the button is under an old message', function (string $button) {
    // The bot has asked for the city since then
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка', 'description' => FakeDescriptionReader::description(cities: []),
    ]);

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У якому місті шукати?'), 1);
    expect($draft->refresh()->text)->toBe('Двушка');
})->with(['draft:conditions:%d', 'draft:condition:%d:price', 'draft:set-rooms:%d:3', 'draft:set-price:%d:any']);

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
