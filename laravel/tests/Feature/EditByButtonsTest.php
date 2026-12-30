<?php

use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\PlaceKind;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchDraft;
use App\Models\User;
use Tests\Fakes\FakeDescriptionReader;

// The button "change by hand": the conditions change by buttons, without the model

const WORDS = 'Двушка в Одессе возле парка, до 15к, без комиссии';

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    // The bot has already read this city
    $this->odesa->feeds()->update(['baseline_at' => now()]);
    $this->search = Search::factory()->for($this->user)->for($this->odesa)->create([
        'text' => WORDS, 'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2,
    ]);
    SearchCriterion::factory()->create([
        'search_id' => $this->search->id, 'wish' => 'Без комісії', 'expected' => Answer::No, 'required' => false,
    ]);
    // Nothing here may ask the model: this one fails at once
    $this->reader = modelUnderstands();
    // The person has pressed "change" under "my search"
    $this->startChange = function (): SearchDraft {
        press("search:change:{$this->search->id}");

        return SearchDraft::sole();
    };
});

it('shows the conditions and the buttons in one message', function () {
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && str_starts_with($request->getRaw('text'), "<b>Змінюємо пошук</b>\n\nМісто: Одеса\nКімнати: 2\nЦіна: до 15 000 грн")
            && str_contains($request->getRaw('text'), "<b>Бажано:</b>\n• Без комісії")
            // nothing is changed yet, so there is nothing to save
            && buttonsIn($request) === [
                '✓ Кімнати й ціна' => "draft:edit:{$draft->id}",
                'Поверх і площа' => "draft:edit-floor:{$draft->id}",
                '1' => "draft:rooms:{$draft->id}:1",
                '✓ 2' => "draft:rooms:{$draft->id}:2",
                '3' => "draft:rooms:{$draft->id}:3",
                '4+' => "draft:rooms:{$draft->id}:4+",
                'усі' => "draft:rooms:{$draft->id}:any",
                '−1 000' => "draft:price:{$draft->id}:-1000",
                '−500' => "draft:price:{$draft->id}:-500",
                '+500' => "draft:price:{$draft->id}:+500",
                '+1 000' => "draft:price:{$draft->id}:+1000",
                'Ціна без межі' => "draft:price:{$draft->id}:any",
                'Скасувати' => "draft:cancel:{$draft->id}",
            ], 1);
});

it('changes a condition, and the search only after the person saves it', function (string $button, array $conditions, string $line) {
    $wish = $this->search->wishes->sole()->only('criterion_id', 'wish', 'expected', 'required');
    $draft = ($this->startChange)();

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), $line)
            && str_contains($request->getRaw('text'), 'натисніть «Зберегти»')
            && (buttonsIn($request)['Зберегти'] ?? null) === "draft:confirm:{$draft->id}:{$draft->fresh()->version()}", 1);
    expect($this->search->refresh()->only('rooms_min', 'rooms_max', 'price_max'))
        ->toBe(['rooms_min' => 2, 'rooms_max' => 2, 'price_max' => 15000]);

    press("draft:confirm:{$draft->id}:{$draft->fresh()->version()}")
        ->assertReply('sendMessage', ['text' => "Готово, пошук змінено.\n\n".__('search.checking')], 2);

    $search = Search::sole();
    expect($search->only('id', 'city_id'))->toBe(['id' => $this->search->id, 'city_id' => $this->odesa->id])
        ->and($search->only('rooms_min', 'rooms_max', 'price_max'))->toBe($conditions)
        ->and($search->wishes->sole()->only('criterion_id', 'wish', 'expected', 'required'))->toEqual($wish)
        // the words of the person stay: the place is only there
        ->and($search->text)->toBe(WORDS."\nВиправлення: {$line}")
        ->and($this->reader->texts)->toBe([]);
})->with([
    ['draft:rooms:%d:3', ['rooms_min' => 3, 'rooms_max' => 3, 'price_max' => 15000], 'Кімнати: 3'],
    ['draft:rooms:%d:4+', ['rooms_min' => 4, 'rooms_max' => null, 'price_max' => 15000], 'Кімнати: від 4'],
    ['draft:rooms:%d:any', ['rooms_min' => null, 'rooms_max' => null, 'price_max' => 15000], 'Кімнати: будь-яка кількість'],
    ['draft:price:%d:+500', ['rooms_min' => 2, 'rooms_max' => 2, 'price_max' => 15500], 'Ціна: до 15 500 грн'],
    ['draft:price:%d:-1000', ['rooms_min' => 2, 'rooms_max' => 2, 'price_max' => 14000], 'Ціна: до 14 000 грн'],
    ['draft:price:%d:any', ['rooms_min' => 2, 'rooms_max' => 2, 'price_max' => null], 'Ціна: будь-яка'],
]);

it('counts every press and keeps one line for a condition', function () {
    $draft = ($this->startChange)();

    foreach (['price:%d:+1000', 'rooms:%d:1', 'price:%d:+1000', 'price:%d:-500', 'rooms:%d:3'] as $button) {
        press('draft:'.sprintf($button, $draft->id));
    }

    expect($draft->refresh()->description)->priceMax->toBe(16500)->roomsMax->toBe(3)
        ->and($draft->text)->toBe(WORDS."\nВиправлення: Ціна: до 16 500 грн\nВиправлення: Кімнати: 3");
});

it('offers prices to start from when there was no limit', function (Currency $currency, array $buttons, int $price) {
    $this->search->update(['price_max' => null, 'price_currency' => $currency]);
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => array_slice(array_keys(buttonsIn($request)), 7, 5) === [...$buttons, '✓ Ціна без межі'], 1);
    press("draft:price:{$draft->id}:{$price}");

    expect($draft->refresh()->description)->priceMax->toBe($price)->currency->toBe($currency);
})->with([
    [Currency::Uah, ['до 10 000', 'до 15 000', 'до 20 000', 'до 30 000'], 20000],
    [Currency::Usd, ['до 300', 'до 400', 'до 500', 'до 700'], 400],
]);

it('marks no button when the rooms are a range', function () {
    $this->search->update(['rooms_min' => 1, 'rooms_max' => 2]);
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Кімнати: від 1 до 2')
            && array_slice(array_keys(buttonsIn($request)), 2, 5) === [1, 2, 3, '4+', 'усі'], 1);
});

it('shows the floor and the area on the second tab', function () {
    $this->search->update(['floor_max' => 9, 'not_last_floor' => true]);
    $draft = ($this->startChange)();

    press("draft:edit-floor:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "Поверх: не вище 9, крім останнього\nПлоща: будь-яка")
            && buttonsIn($request) === [
                'Кімнати й ціна' => "draft:edit:{$draft->id}",
                '✓ Поверх і площа' => "draft:edit-floor:{$draft->id}",
                'Не перший' => "draft:floor:{$draft->id}:not-first",
                '✓ Не останній' => "draft:floor:{$draft->id}:not-last",
                '−5 пов.' => "draft:floor:{$draft->id}:-5",
                '−1 пов.' => "draft:floor:{$draft->id}:-1",
                '+1 пов.' => "draft:floor:{$draft->id}:+1",
                '+5 пов.' => "draft:floor:{$draft->id}:+5",
                'Будь-який поверх' => "draft:floor:{$draft->id}:any",
                'від 30 м²' => "draft:area:{$draft->id}:30",
                'від 40 м²' => "draft:area:{$draft->id}:40",
                'від 50 м²' => "draft:area:{$draft->id}:50",
                'від 60 м²' => "draft:area:{$draft->id}:60",
                '✓ Будь-яка площа' => "draft:area:{$draft->id}:any",
                'Скасувати' => "draft:cancel:{$draft->id}",
            ], 1);
});

it('changes the floor', function (array $before, array $presses, array $after, string $line) {
    $columns = ['floor_min', 'floor_max', 'not_last_floor'];
    $this->search->update(array_combine($columns, $before));
    $draft = ($this->startChange)();

    foreach ($presses as $press) {
        // the tab stays open
        press("draft:floor:{$draft->id}:{$press}")
            ->assertRaw(fn ($request) => isset(buttonsIn($request)['✓ Поверх і площа']), 1);
    }
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(array_values($this->search->refresh()->only($columns)))->toBe($after)
        ->and($this->search->text)->toBe(WORDS."\nВиправлення: {$line}");
})->with([
    'not the first' => [[null, null, false], ['not-first'], [2, null, false], 'Поверх: не нижче 2'],
    'the first again' => [[2, 9, false], ['not-first'], [null, 9, false], 'Поверх: не вище 9'],
    'not the last' => [[null, 9, false], ['not-last'], [null, 9, true], 'Поверх: не вище 9, крім останнього'],
    'the last again' => [[2, 9, true], ['not-last'], [2, 9, false], 'Поверх: від 2 до 9'],
    'from no limit' => [[null, null, false], ['9', '+1', '+5'], [null, 15, false], 'Поверх: не вище 15'],
    'down to the lowest one, not below' => [[4, 9, false], ['-5'], [4, 4, false], 'Поверх: 4'],
    'any' => [[2, 9, true], ['any'], [null, null, false], 'Поверх: будь-який'],
]);

it('does not leave a search without any floor', function () {
    $this->search->update(['floor_max' => 1]);
    $draft = ($this->startChange)();

    press("draft:floor:{$draft->id}:not-first");

    expect($draft->refresh()->description)->toBeNull();
});

it('changes the area', function (array $before, array $presses, array $after, string $line) {
    $this->search->update(array_combine(['area_min', 'area_max'], $before));
    $draft = ($this->startChange)();

    foreach ($presses as $press) {
        press("draft:area:{$draft->id}:{$press}")
            ->assertRaw(fn ($request) => isset(buttonsIn($request)['✓ Поверх і площа']), 1);
    }
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(array_values($this->search->refresh()->only('area_min', 'area_max')))->toBe($after)
        ->and($this->search->text)->toBe(WORDS."\nВиправлення: {$line}");
})->with([
    'from no limit' => [[null, null], ['40', '+5'], [45, null], 'Площа: від 45 м²'],
    'down to the lowest one, not below' => [[15, null], ['-10'], [10, null], 'Площа: від 10 м²'],
    'up to the largest one, not above' => [[45, 50], ['+10'], [50, 50], 'Площа: 50 м²'],
    'any' => [[45, 70], ['any'], [null, null], 'Площа: будь-яка'],
]);

it('tells the model about the change at the next correction in words', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");
    $reader = modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, roomsMin: 3, roomsMax: 3));

    say('до 17');

    expect($reader->texts)->toBe([WORDS."\nВиправлення: Кімнати: 3\nВиправлення: до 17"]);
});

it('changes nothing by what is already there or cannot be pressed', function (string $button) {
    $this->search->update(['price_max' => 500, 'floor_min' => 4, 'area_max' => 40]);
    $draft = ($this->startChange)();

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => ! isset(buttonsIn($request)['Зберегти']), 1);

    expect($draft->refresh())->description->toBeNull()->text->toBe(WORDS);
})->with([
    'the same rooms' => 'draft:rooms:%d:2',
    'made up rooms' => 'draft:rooms:%d:99',
    'a price of zero' => 'draft:price:%d:-500',
    'a made up step' => 'draft:price:%d:+7',
    'a price to start from, but there is one' => 'draft:price:%d:20000',
    'not a price' => 'draft:price:%d:abc',
    'up to a floor below the lowest one' => 'draft:floor:%d:3',
    'a step of a floor, but there is no highest one' => 'draft:floor:%d:+1',
    'an area above the largest one' => 'draft:area:%d:50',
    'not a floor' => 'draft:floor:%d:abc',
]);

it('changes a new search too, before it is created', function () {
    $this->search->delete();
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка в Одессе', 'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2),
    ]);

    press("draft:rooms:{$draft->id}:1");
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->only('rooms_min', 'rooms_max'))->toBe(['rooms_min' => 1, 'rooms_max' => 1]);
});

it('does not save by an old button what the person has not seen there', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");
    $old = $draft->refresh()->version();
    press("draft:price:{$draft->id}:+500");

    press("draft:confirm:{$draft->id}:{$old}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 15 500 грн'), 1);

    expect($this->search->refresh()->rooms_min)->toBe(2);
});

it('shows the present step when the button is under an old message', function (string $button) {
    // The bot has asked for the city since then
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка', 'description' => FakeDescriptionReader::description(cities: []),
    ]);

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У якому місті шукати?'), 1);
    expect($draft->refresh()->text)->toBe('Двушка');
})->with(['draft:edit:%d', 'draft:edit-floor:%d', 'draft:rooms:%d:3', 'draft:price:%d:any', 'draft:floor:%d:any', 'draft:area:%d:any']);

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
    press("draft:edit:{$draft->id}");
    $this->travel(4)->minutes();

    expect($this->user->isBusyWithSearch())->toBeTrue();
});

it('changes the city and leaves its places behind', function () {
    $kyiv = cityWithFeed('Київ');
    // the bot does not search there yet
    City::factory()->create(['name' => 'Львів']);
    $this->search->places()->create(['kind' => PlaceKind::District, 'mention' => 'Аркадія', 'wanted' => true]);
    $draft = ($this->startChange)();

    press("draft:edit-city:{$draft->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'місця з пошуку зникнуть')
            && array_slice(array_keys(buttonsIn($request)), 2, 3) === ['✓ Місто', 'Київ', '✓ Одеса'], 1);
    press("draft:to-city:{$draft->id}:{$kyiv->id}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Місто: Київ') && ! str_contains($request->getRaw('text'), 'Аркадія'), 1);
    $draft->refresh();
    expect($draft->text)->toBe(WORDS."\nВиправлення: Місто: Київ")
        ->and($this->search->refresh()->city_id)->toBe($this->odesa->id);

    press("draft:confirm:{$draft->id}:{$draft->version()}");
    expect($this->search->refresh()->city_id)->toBe($kyiv->id)
        ->and($this->search->price_max)->toBe(15000)
        ->and($this->search->places)->toHaveCount(0);
});

it('does not offer to choose when there is one city', function () {
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")->assertRaw(fn ($request) => ! in_array('Місто', array_keys(buttonsIn($request)), true), 1);
    // made up
    press("draft:to-city:{$draft->id}:999");
    expect($draft->refresh()->city_id)->toBe($this->odesa->id);
});
