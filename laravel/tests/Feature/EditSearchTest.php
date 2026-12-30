<?php

use App\Enums\Answer;
use App\Enums\DecisionStatus;
use App\Enums\SearchStatus;
use App\Exceptions\ModelFailed;
use App\Jobs\MatchListing;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchDraft;
use App\Models\User;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Fakes\FakeDescriptionReader;

// The button "change" under "my search"

function confirmChange(): FakeNutgram
{
    $draft = SearchDraft::sole();

    return press("draft:confirm:{$draft->id}:{$draft->version()}");
}

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    $this->search = Search::factory()->for($this->user)->for($this->odesa)->create([
        'text' => 'Двушка в Одессе до 15к, можно с котом', 'price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2,
    ]);
    SearchCriterion::factory()->create(['search_id' => $this->search->id, 'wish' => 'Можна з котом', 'required' => true]);
});

it('shows the search as it is and asks what to change', function () {
    press("search:change:{$this->search->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertRaw(fn ($request) => $request->getRaw('message_id') == 77
            && str_starts_with($request->getRaw('text'), "<b>Зараз пошук такий</b>\n\nМісто: Одеса\nКімнати: 2\nЦіна: до 15 000 грн")
            && str_contains($request->getRaw('text'), 'Напишіть, що змінити')
            && array_keys(buttonsIn($request)) === ['Змінити вручну', 'Скасувати'], 1);
});

it('works as before until the change is confirmed', function () {
    $reader = modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));
    press("search:change:{$this->search->id}");

    // as short as people write
    say('до 17')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зміни:</b>')
        && str_contains($request->getRaw('text'), "\n\n<b>Зрозумів так</b>\n\nМісто: Одеса")
        && str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1);

    expect($reader->texts)->toBe(["Двушка в Одессе до 15к, можно с котом\nВиправлення: до 17"])
        // the reader keeps what the correction does not touch
        ->and($reader->currents[0])->priceMax->toBe(15000)->roomsMin->toBe(2)->wishes->toHaveCount(1)
        ->and($this->search->refresh()->price_max)->toBe(15000)
        ->and($this->search->status)->toBe(SearchStatus::Active)
        ->and($this->search->wishes)->toHaveCount(1);
});

it('says over the summary what has changed since the search was saved', function () {
    $cat = $this->search->wishes->sole();
    $wishes = [new DescribedWish('Можна з котом', $cat->criterion_id, $cat->criterion->question, Answer::Yes, required: true)];
    modelUnderstands(
        FakeDescriptionReader::description(priceMax: 17000, roomsMin: 2, roomsMax: 2, wishes: $wishes),
        FakeDescriptionReader::description(priceMax: 17000, roomsMin: 3, roomsMax: 3, wishes: $wishes),
    );
    press("search:change:{$this->search->id}");
    say('до 17');

    // both of them, as on the screen with the buttons
    say('краще 3 кімнати')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), <<<'TEXT'
        <b>Зміни:</b>
        • Кімнати: 2 → 3
        • Ціна: до 15 000 грн → до 17 000 грн

        <b>Зрозумів так</b>
        TEXT), 1);
});

it('changes the same search when the person confirms', function (SearchStatus $status) {
    $this->odesa->feeds()->update(['baseline_at' => now()]);
    $this->search->update(['status' => $status]);
    $sent = Decision::factory()->for($this->search)->create(['sent_at' => now()]);
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, wishes: [
        new DescribedWish('Є ліфт', null, 'Чи є ліфт?', Answer::Yes, required: true),
    ]));
    press("search:change:{$this->search->id}");
    say('до 17, кота прибери, потрібен ліфт');

    confirmChange()
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Ціна: до 17 000 грн'), 1)
        ->assertReply('sendMessage', ['text' => 'Готово, пошук змінено.'.($status === SearchStatus::Active ? "\n\n".__('search.checking') : '')], 2);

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
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));
    press("search:change:{$this->search->id}");
    say('до 17');

    press('draft:cancel:'.SearchDraft::sole()->id)
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>')
            && str_contains($request->getRaw('text'), 'Ціна: до 15 000 грн'), 1);

    expect($this->search->refresh()->price_max)->toBe(15000)
        ->and(SearchDraft::count())->toBe(0);
});

it('tells the model the conditions when the search was not created in the bot', function () {
    $this->search->update(['text' => null]);
    $reader = modelUnderstands(FakeDescriptionReader::description());
    press("search:change:{$this->search->id}");

    say('до 17');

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
    modelUnderstands($result);
    press("search:change:{$this->search->id}");

    say('що ти вмієш?')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), $answer), 1);

    expect(SearchDraft::sole())
        ->text->toBe('Двушка в Одессе до 15к, можно с котом')
        ->city_id->toBe($this->odesa->id);
})->with([
    'not a search' => [fn () => FakeDescriptionReader::description(isSearch: false), 'Не бачу в цьому повідомленні нічого про пошук'],
    'the model failed' => [new ModelFailed('Overloaded.'), 'Не вдалося прочитати це повідомлення'],
]);

it('goes with the search when it is deleted', function () {
    press("search:change:{$this->search->id}");

    $this->search->delete();

    expect(SearchDraft::count())->toBe(0);
});

it('checks the flats that waited for the end of the change by the new conditions', function (?string $status) {
    Queue::fake();
    $waiting = Decision::factory()->for($this->search)->for(Listing::factory()->for($this->odesa)->state(['status' => $status]))->create();
    $sent = Decision::factory()->for($this->search)->create(['sent_at' => now()]);
    $rejected = Decision::factory()->for($this->search)->create(['status' => DecisionStatus::Rejected]);
    $fromPause = Decision::factory()->for($this->search)->create();
    $fromPause->forceFill(['created_at' => now()->subDay()])->save();
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));
    press("search:change:{$this->search->id}");
    say('до 17');

    confirmChange();

    Queue::assertPushed(MatchListing::class, 1);
    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->listing->is($waiting->listing)
        && $job->searchId === $this->search->id && $job->started === $this->search->refresh()->started_at->getTimestamp());
    expect(Decision::orderBy('id')->pluck('id')->all())->toBe([$sent->id, $rejected->id, $fromPause->id]);
})->with(['from the catalogue' => 'active', 'from an old feed' => null]);

it('keeps cards waiting while the person goes on, and lets them go after', function () {
    modelUnderstands(FakeDescriptionReader::description(priceMax: 16000), FakeDescriptionReader::description(priceMax: 17000));
    press("search:change:{$this->search->id}");
    expect($this->user->isBusyWithSearch())->toBeTrue();

    $this->travel(4)->minutes();
    say('до 16');
    $this->travel(4)->minutes();
    expect($this->user->isBusyWithSearch())->toBeTrue();

    confirmChange();
    expect($this->user->isBusyWithSearch())->toBeFalse();
});
