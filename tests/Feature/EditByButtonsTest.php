<?php

use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchDraft;
use App\Models\User;
use App\Questions\Answer;
use Tests\Fakes\FakeDescriptionReader;

// The button "change by hand": the conditions change without the model

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->search = Search::factory()->for($this->user)->for($this->odesa)->create([
        'text' => 'Двушка в Одессе возле парка, до 15к, без комиссии', 'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2,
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

it('shows the conditions and what can be changed', function () {
    $draft = ($this->startChange)();

    press("draft:edit:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && str_starts_with($request->getRaw('text'), "<b>Змінюємо пошук</b>\n\nМісто: Одеса\nКімнати: 2\nЦіна: до 15 000 грн")
            && str_contains($request->getRaw('text'), "<b>Бажано:</b>\n• Без комісії")
            // nothing is changed yet, so there is nothing to confirm
            && array_keys(buttonsIn($request)) === ['Кімнати', 'Скасувати'], 1);
});

it('asks how many rooms', function () {
    $draft = ($this->startChange)();

    press("draft:edit-rooms:{$draft->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), "<b>Кімнати: 2</b>\n\nСкільки кімнат шукати?")
            && buttonsIn($request) === [
                '1' => "draft:rooms:{$draft->id}:1",
                '2' => "draft:rooms:{$draft->id}:2",
                '3' => "draft:rooms:{$draft->id}:3",
                '4+' => "draft:rooms:{$draft->id}:4+",
                'Будь-яка кількість' => "draft:rooms:{$draft->id}:any",
                'Назад' => "draft:edit:{$draft->id}",
            ], 1);
});

it('changes the rooms, and the search only after the person confirms', function (string $button, ?int $min, ?int $max, string $line) {
    $wish = $this->search->wishes->sole()->only('criterion_id', 'wish', 'expected', 'required');
    $draft = ($this->startChange)();

    press("draft:rooms:{$draft->id}:{$button}")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), $line)
            && str_contains($request->getRaw('text'), 'натисніть «Підтвердити»')
            && array_keys(buttonsIn($request)) === ['Кімнати', 'Підтвердити', 'Скасувати'], 1);
    expect($this->search->refresh()->rooms_min)->toBe(2);

    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    $search = Search::sole();
    expect($search->only('id', 'city_id', 'price_max', 'rooms_min', 'rooms_max'))->toBe([
        'id' => $this->search->id, 'city_id' => $this->odesa->id, 'price_max' => 15000, 'rooms_min' => $min, 'rooms_max' => $max,
    ])
        ->and($search->wishes->sole()->only('criterion_id', 'wish', 'expected', 'required'))->toEqual($wish)
        // the words of the person stay: the place is only there
        ->and($search->text)->toBe("Двушка в Одессе возле парка, до 15к, без комиссии\nВиправлення: {$line}")
        ->and($this->reader->texts)->toBe([]);
})->with([
    ['1', 1, 1, 'Кімнати: 1'],
    ['3', 3, 3, 'Кімнати: 3'],
    ['4+', 4, null, 'Кімнати: від 4'],
    ['any', null, null, 'Кімнати: будь-яка кількість'],
]);

it('tells the model about the change at the next correction in words', function () {
    $draft = ($this->startChange)();
    press("draft:rooms:{$draft->id}:3");
    $reader = modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, roomsMin: 3, roomsMax: 3));

    say('до 17');

    expect($reader->texts)->toBe(["Двушка в Одессе возле парка, до 15к, без комиссии\nВиправлення: Кімнати: 3\nВиправлення: до 17"]);
});

it('keeps one line for several presses', function () {
    $draft = ($this->startChange)();

    foreach (['1', '3', '4+', '3'] as $button) {
        press("draft:rooms:{$draft->id}:{$button}");
    }

    expect($draft->refresh()->text)->toBe("Двушка в Одессе возле парка, до 15к, без комиссии\nВиправлення: Кімнати: 3");
});

it('changes nothing by the number that is already there, or by a made up one', function (string $button) {
    $draft = ($this->startChange)();

    press("draft:rooms:{$draft->id}:{$button}")
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Кімнати', 'Скасувати'], 1);

    expect($draft->refresh())
        ->description->toBeNull()
        ->text->toBe($this->search->text);
})->with(['2', '99']);

it('changes a new search too, before it is confirmed', function () {
    $this->search->delete();
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка в Одессе', 'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(roomsMin: 2, roomsMax: 2),
    ]);

    press("draft:rooms:{$draft->id}:1");
    press("draft:confirm:{$draft->id}:{$draft->refresh()->version()}");

    expect(Search::sole()->only('rooms_min', 'rooms_max'))->toBe(['rooms_min' => 1, 'rooms_max' => 1]);
});

it('shows the present step when the button is under an old message', function (string $button) {
    // The bot has asked for the city since then
    $draft = SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка', 'description' => FakeDescriptionReader::description(cities: []),
    ]);

    press(sprintf($button, $draft->id))
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'У якому місті шукати?'), 1);
})->with(['draft:edit:%d', 'draft:edit-rooms:%d', 'draft:rooms:%d:3']);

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
