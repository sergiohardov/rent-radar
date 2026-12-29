<?php

use App\Ai\ModelMistakes;
use App\Enums\Answer;
use App\Enums\FeedbackReason;
use App\Enums\FeedbackStatus;
use App\Filament\Resources\Feedback\FeedbackResource;
use App\Filament\Resources\Feedback\Pages\ListFeedback;
use App\Models\Admin;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

// "The bot is wrong" under a card, and what an admin does with it

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->cat = Criterion::factory()->create(['question' => 'Чи можна з котом?']);
    $this->search = Search::factory()->for($this->user)->create(['price_max' => 15000]);
    $this->search->wishes()->create(['criterion_id' => $this->cat->id, 'wish' => 'Можна з котом', 'expected' => Answer::Yes, 'required' => true]);
    $this->decision = Decision::factory()->for($this->search)->for(Listing::factory()->state(['description' => 'Без тварин']))
        ->create(['telegram_message_id' => 55]);
    ListingAnswer::create(['listing_id' => $this->decision->listing_id, 'criterion_id' => $this->cat->id, 'answer' => Answer::Yes, 'quote' => 'тварин']);
    $this->pressed = fn (string $button) => press("feedback:{$button}");
});

it('asks under the card what is wrong', function () {
    ($this->pressed)("ask:{$this->decision->id}")
        ->assertReply('sendMessage', ['text' => 'Що не так із цією квартирою?'], 1)
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Не те місце', 'Ціна, кімнати чи поверх', 'Побажання', 'Вже неактуально', 'Просто не подобається', 'Скасувати']
            && $request->getRaw('reply_parameters')['message_id'] === 55, 1);
});

it('keeps the complaint with what the bot has decided by', function () {
    ($this->pressed)("reason:{$this->decision->id}:place")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Записав, дякую.') && buttonsIn($request) === ['Готово' => 'feedback:done'], 1);

    // both may change or go, the snapshot stays
    $this->decision->listing->update(['description' => 'Можна з котом']);
    $this->search->delete();

    $feedback = Feedback::sole();
    expect($feedback->only('user_id', 'decision_id', 'reason', 'status'))
        ->toBe(['user_id' => $this->user->id, 'decision_id' => null, 'reason' => FeedbackReason::Place, 'status' => FeedbackStatus::New])
        ->and($feedback->snapshot['listing']['description'])->toBe('Без тварин')
        ->and($feedback->snapshot['search'])->toContain('Ціна: до 15 000 грн')
        ->and($feedback->snapshot['card'])->toContain('✅ Можна з котом')
        ->and($feedback->snapshot['answers'])->toBe([['question' => 'Чи можна з котом?', 'answer' => 'yes', 'quote' => 'тварин']]);
});

it('asks which wish is broken', function () {
    ($this->pressed)("reason:{$this->decision->id}:wish")
        ->assertRaw(fn ($request) => array_keys(buttonsIn($request)) === ['Можна з котом', 'Цього немає в пошуку', 'Назад', 'Скасувати'], 1);
    expect(Feedback::count())->toBe(0);

    ($this->pressed)("wish:{$this->decision->id}:{$this->cat->id}");

    expect(Feedback::sole()->only('reason', 'criterion_id'))->toBe(['reason' => FeedbackReason::Wish, 'criterion_id' => $this->cat->id]);
});

it('goes back from the wishes to the reasons', function () {
    ($this->pressed)("back:{$this->decision->id}")
        ->assertReply('editMessageText', ['text' => 'Що не так із цією квартирою?'], 1)
        ->assertRaw(fn ($request) => array_key_first(buttonsIn($request)) === 'Не те місце', 1);
});

it('keeps nothing when the person changes their mind', function () {
    ($this->pressed)('cancel')
        ->assertReply('editMessageText', ['text' => 'Скасовано, нічого не записав.'], 1)
        ->assertRaw(fn ($request) => buttonsIn($request) === [], 1);

    expect(Feedback::count())->toBe(0);
});

it('does not take for a mistake what the bot was not told', function () {
    ($this->pressed)("wish:{$this->decision->id}:0")
        ->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'Додайте побажання в пошук'), 1);

    expect(Feedback::count())->toBe(0);
});

it('does not count what is not about the bot', function (string $reason, FeedbackStatus $status) {
    ($this->pressed)("reason:{$this->decision->id}:{$reason}");

    expect(Feedback::sole()->status)->toBe($status);
})->with([
    ['not_liked', FeedbackStatus::Rejected],
    ['outdated', FeedbackStatus::Rejected],
    ['fields', FeedbackStatus::New],
]);

it('takes the next message for a comment, even while a search is being changed', function () {
    SearchDraft::factory()->create(['user_id' => $this->user->id]);
    ($this->pressed)("reason:{$this->decision->id}:place");

    say(str_repeat('я', 501))->assertReplyText('Задовго: я запишу до 500 символів. Скоротіть, будь ласка.');
    say('Це Таїрова, а не Аркадія')->assertReplyText('Дякую, передав адміністратору.');
    // only one message is
    say('Привіт!')->assertReplyText(__('draft.too_short'));

    expect(Feedback::sole()->comment)->toBe('Це Таїрова, а не Аркадія');
});

it('waits for a comment only for a while', function (Closure $meanwhile) {
    ($this->pressed)("reason:{$this->decision->id}:place");
    $meanwhile->call($this);

    say('Привіт!');

    expect(Feedback::sole()->comment)->toBeNull();
})->with([
    'done is pressed' => [fn () => ($this->pressed)('done')],
    'ten minutes' => [fn () => Carbon::setTestNow(now()->addMinutes(11))],
]);

it('keeps one complaint for a card and changes its reason', function () {
    ($this->pressed)("reason:{$this->decision->id}:place");
    ($this->pressed)("reason:{$this->decision->id}:fields");

    expect(Feedback::sole()->reason)->toBe(FeedbackReason::Fields);
});

it('gives nothing to a stranger', function (string $button) {
    User::factory()->create(['telegram_id' => 2]);

    press("feedback:{$button}", telegramId: 2)->assertReply('answerCallbackQuery', ['text' => 'Цього пошуку вже немає'], 0);

    expect(Feedback::count())->toBe(0);
})->with(fn () => ['ask:1', 'back:1', 'reason:1:place', 'wish:1:1', 'reason:made-up:place']);

it('lets an admin decide', function (array $arguments, FeedbackStatus $status) {
    ($this->pressed)("reason:{$this->decision->id}:place");
    say('Не та вулиця');
    $feedback = Feedback::sole();
    $this->actingAs(Admin::factory()->create());
    expect(FeedbackResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListFeedback::class)
        ->assertCanSeeTableRecords([$feedback])
        ->assertSee('Не те місце')
        ->mountAction(TestAction::make('look')->table($feedback))
        ->assertSee('Не та вулиця')
        ->assertMountedActionModalSee('Чи можна з котом? Так «тварин»')
        ->callMountedAction($arguments);

    expect($feedback->refresh()->status)->toBe($status)
        ->and(FeedbackResource::getNavigationBadge())->toBeNull();
})->with([
    'the bot was wrong' => [[], FeedbackStatus::Confirmed],
    'it was not' => [['reject' => true], FeedbackStatus::Rejected],
]);

it('turns a mistake of the model into a labelled listing', function () {
    ($this->pressed)("wish:{$this->decision->id}:{$this->cat->id}");
    $feedback = Feedback::sole();
    $this->actingAs(Admin::factory()->create());

    $page = Livewire::test(ListFeedback::class)
        ->assertActionHidden('export')
        ->callAction(TestAction::make('look')->table($feedback), ['right_answer' => 'no']);

    $page->assertActionVisible('export')->callAction('export')->assertFileDownloaded('cases-from-feedback.json');
    $cases = app(ModelMistakes::class)->all();
    expect($cases['questions'])->toBe(["q{$this->cat->id}" => 'Чи можна з котом?'])
        ->and($cases['cases'][0]['listing']['description'])->toBe('Без тварин')
        ->and($cases['cases'][0]['expected'])->toBe(["q{$this->cat->id}" => ['no']]);
});

it('keeps an edit made after opening the search out of the previous complaint', function () {
    ($this->pressed)("reason:{$this->decision->id}:place");
    press("search:change:{$this->search->id}");
    say('Привіт!');
    expect(Feedback::sole()->comment)->toBeNull();
});

it('does not reopen a dismissed complaint on another press', function () {
    ($this->pressed)("reason:{$this->decision->id}:place");
    Feedback::sole()->update(['status' => FeedbackStatus::Rejected]);
    ($this->pressed)("reason:{$this->decision->id}:fields");
    expect(Feedback::sole()->status)->toBe(FeedbackStatus::Rejected);
});
