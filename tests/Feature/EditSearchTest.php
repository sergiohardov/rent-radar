<?php

use App\Ai\ModelFailed;
use App\Descriptions\DescribedWish;
use App\Descriptions\Description;
use App\Descriptions\DescriptionReader;
use App\Jobs\MatchListing;
use App\Matching\DecisionStatus;
use App\Matching\SearchStatus;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchDraft;
use App\Models\User;
use App\Questions\Answer;
use App\Sources\SourceName;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Fakes\FakeDescriptionReader;

// The button "change" under "my search"

function ask(string $text): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'text' => $text,
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => 'private'],
    ])->reply();
}

function push(string $button): FakeNutgram
{
    return app(Nutgram::class)->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private']],
        'data' => $button,
    ])->reply();
}

function understands(Description|ModelFailed ...$results): FakeDescriptionReader
{
    app()->instance(DescriptionReader::class, $reader = new FakeDescriptionReader(...$results));

    return $reader;
}

function confirmChange(): FakeNutgram
{
    $draft = SearchDraft::sole();

    return push("draft:confirm:{$draft->id}:{$draft->version()}");
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = City::factory()->create(['name' => 'Одеса']);
    $this->odesa->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);
    $this->search = Search::factory()->for($this->user)->for($this->odesa)->create([
        'text' => 'Двушка в Одессе до 15к, можно с котом', 'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2,
    ]);
    SearchCriterion::factory()->create(['search_id' => $this->search->id, 'wish' => 'Можна з котом', 'required' => true]);
});

it('shows the search as it is and asks what to change', function () {
    push("search:change:{$this->search->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && str_starts_with($request->getRaw('text'), "<b>Зараз пошук такий</b>\n\nМісто: Одеса\nКімнати: 2\nЦіна: до 15 000 грн")
            && str_contains($request->getRaw('text'), 'Напишіть, що змінити')
            && array_column(json_decode($request->getRaw('reply_markup'), true)['inline_keyboard'][0], 'text') === ['Скасувати'], 1);
});

it('works as before until the change is confirmed', function () {
    $reader = understands(FakeDescriptionReader::description(priceMax: 17000));
    push("search:change:{$this->search->id}");

    // as short as people write
    ask('до 17')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>')
        && str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1);

    expect($reader->texts)->toBe(["Двушка в Одессе до 15к, можно с котом\nВиправлення: до 17"])
        ->and($this->search->refresh()->price_max)->toBe(15000)
        ->and($this->search->status)->toBe(SearchStatus::Active)
        ->and($this->search->wishes)->toHaveCount(1);
});

it('changes the same search when the person confirms', function (SearchStatus $status) {
    $this->search->update(['status' => $status]);
    $sent = Decision::factory()->for($this->search)->create(['sent_at' => now()]);
    understands(FakeDescriptionReader::description(priceMax: 17000, wishes: [
        new DescribedWish('Є ліфт', null, 'Чи є ліфт?', Answer::Yes, required: true),
    ]));
    push("search:change:{$this->search->id}");
    ask('до 17, кота прибери, потрібен ліфт');

    confirmChange()
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1)
        ->assertReply('sendMessage', ['text' => 'Готово, пошук змінено.'], 2);

    $search = Search::sole();
    expect($search->id)->toBe($this->search->id)
        ->and($search->only('price_max', 'rooms_min', 'status'))->toBe(['price_max' => 17000, 'rooms_min' => null, 'status' => $status])
        ->and($search->wishes->pluck('wish')->all())->toBe(['Є ліфт'])
        // the next change will be read together with this one
        ->and($search->text)->toBe("Двушка в Одессе до 15к, можно с котом\nВиправлення: до 17, кота прибери, потрібен ліфт")
        // "more photos" under the old cards still works
        ->and($sent->fresh())->not->toBeNull()
        ->and(SearchDraft::count())->toBe(0);
})->with([SearchStatus::Active, SearchStatus::Paused]);

it('leaves the search as it was when the person cancels', function () {
    understands(FakeDescriptionReader::description(priceMax: 17000));
    push("search:change:{$this->search->id}");
    ask('до 17');

    push('draft:cancel:'.SearchDraft::sole()->id)
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>')
            && str_contains($request->getRaw('text'), 'Ціна: до 15 000 грн'), 1);

    expect($this->search->refresh()->price_max)->toBe(15000)
        ->and(SearchDraft::count())->toBe(0);
});

it('tells the model the conditions when the search was not created in the bot', function () {
    $this->search->update(['text' => null]);
    $reader = understands(FakeDescriptionReader::description());
    push("search:change:{$this->search->id}");

    ask('до 17');

    expect($reader->texts[0])->toBe(<<<'TEXT'
        Місто: Одеса
        Кімнати: 2
        Ціна: до 15 000 грн
        Поверх: будь-який
        Площа: будь-яка

        Обов'язково:
        • Можна з котом
        Виправлення: до 17
        TEXT);
});

it('asks for the change again when the first one is of no use', function (Description|ModelFailed $result, string $answer) {
    Exceptions::fake();
    understands($result);
    push("search:change:{$this->search->id}");

    ask('що ти вмієш?')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), $answer), 1);

    expect(SearchDraft::sole())
        ->text->toBe('Двушка в Одессе до 15к, можно с котом')
        ->city_id->toBe($this->odesa->id);
})->with([
    'not a search' => [fn () => FakeDescriptionReader::description(isSearch: false), '<b>Зараз пошук такий</b>'],
    'the model failed' => [new ModelFailed('Overloaded.'), 'Не вдалося прочитати це повідомлення'],
]);

it('goes with the search when it is deleted', function () {
    push("search:change:{$this->search->id}");

    $this->search->delete();

    expect(SearchDraft::count())->toBe(0);
});

it('checks the flats that waited for the end of the change by the new conditions', function () {
    Queue::fake();
    $waiting = Decision::factory()->for($this->search)->for(Listing::factory()->for($this->odesa))->create();
    $sent = Decision::factory()->for($this->search)->create(['sent_at' => now()]);
    $rejected = Decision::factory()->for($this->search)->create(['status' => DecisionStatus::Rejected]);
    $fromPause = Decision::factory()->for($this->search)->create();
    $fromPause->forceFill(['created_at' => now()->subDay()])->save();
    understands(FakeDescriptionReader::description(priceMax: 17000));
    push("search:change:{$this->search->id}");
    ask('до 17');

    confirmChange();

    Queue::assertPushed(MatchListing::class, 1);
    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->listing->is($waiting->listing));
    expect(Decision::pluck('id')->all())->toBe([$sent->id, $rejected->id, $fromPause->id]);
});

it('keeps cards waiting while the person goes on, and lets them go after', function () {
    understands(FakeDescriptionReader::description(priceMax: 16000), FakeDescriptionReader::description(priceMax: 17000));
    push("search:change:{$this->search->id}");
    expect($this->user->isBusyWithSearch())->toBeTrue();

    $this->travel(4)->minutes();
    ask('до 16');
    $this->travel(4)->minutes();
    expect($this->user->isBusyWithSearch())->toBeTrue();

    confirmChange();
    expect($this->user->isBusyWithSearch())->toBeFalse();
});
