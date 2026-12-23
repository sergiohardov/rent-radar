<?php

use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * A person with the Telegram id 1 sends a message.
 *
 * @param  string|array<string, mixed>  $message  a text, or a whole message as Telegram describes it
 */
function tell(string|array $message): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => 'private'],
        ...(is_string($message) ? ['text' => $message] : $message),
    ])->reply();
}

function pressUnderDraft(string $button, int $telegramId = 1): FakeNutgram
{
    return app(Nutgram::class)->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => $telegramId, 'type' => 'private']],
        'data' => $button,
    ])->reply();
}

const DESCRIPTION = 'Двокімнатна в Одесі, до 15 тисяч гривень, можна з котом';

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
});

it('asks to describe the flat and waits', function () {
    tell('Створити пошук')
        ->assertCalled('sendMessage')
        ->assertReplyText(__('draft.ask', ['max' => 1000]));

    expect(SearchDraft::sole())
        ->user_id->toBe($this->user->id)
        ->text->toBeNull();
});

it('takes the next message as the description', function () {
    tell('Створити пошук');

    tell("  Ціна < 15 тисяч,\nОдеса  ")->assertRaw(fn ($request) => str_contains($request->getRaw('text'), "Ціна &lt; 15 тисяч,\nОдеса\n")
        && array_column($request->getRaw('reply_markup')['inline_keyboard'][0], 'text') === ['Написати інакше', 'Скасувати']);

    expect(SearchDraft::sole()->text)->toBe("Ціна < 15 тисяч,\nОдеса")
        // it is not a search yet: nobody has read or confirmed it
        ->and(Search::count())->toBe(0);
});

it('goes on after the person comes back', function () {
    SearchDraft::factory()->create(['user_id' => $this->user->id, 'text' => DESCRIPTION]);

    tell('Створити пошук')->assertRaw(fn ($request) => str_contains($request->getRaw('text'), DESCRIPTION));

    expect(SearchDraft::sole()->text)->toBe(DESCRIPTION);
});

it('refuses what it cannot read and waits for another try', function (string|array $message, string $answer) {
    SearchDraft::factory()->create(['user_id' => $this->user->id]);

    tell($message)->assertCalled('sendMessage')->assertReplyText($answer);
    expect(SearchDraft::sole()->isWaiting())->toBeTrue();

    tell(DESCRIPTION);
    expect(SearchDraft::sole()->text)->toBe(DESCRIPTION);
})->with([
    'too short' => ['Привіт!', fn () => __('draft.too_short')],
    'too long' => [str_repeat('і', 1001), fn () => __('draft.too_long', ['length' => 1001, 'max' => 1000])],
    'a photo' => [['photo' => [['file_id' => 'a', 'file_unique_id' => 'b', 'width' => 1, 'height' => 1]]], fn () => __('draft.only_text')],
    'a voice' => [['voice' => ['file_id' => 'a', 'file_unique_id' => 'b', 'duration' => 1]], fn () => __('draft.only_text')],
]);

it('takes the longest description, emoji too', function () {
    SearchDraft::factory()->create(['user_id' => $this->user->id]);

    tell(str_repeat('🏠', 1000));

    expect(mb_strlen(SearchDraft::sole()->text))->toBe(1000);
});

it('does not take a later message for the description', function () {
    SearchDraft::factory()->create(['user_id' => $this->user->id, 'text' => DESCRIPTION]);

    tell('А ще хочу балкон і ліфт')->assertReplyText(__('bot.hint.create_search'));

    expect(SearchDraft::sole()->text)->toBe(DESCRIPTION);
});

it('lets the person write it again', function () {
    $draft = SearchDraft::factory()->create(['user_id' => $this->user->id, 'text' => DESCRIPTION]);

    pressUnderDraft("draft:rewrite:{$draft->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('editMessageText', ['message_id' => 77, 'text' => __('draft.ask', ['max' => 1000])], 1);
    tell('Однокімнатна в Києві до 20 тисяч');

    expect(SearchDraft::sole()->text)->toBe('Однокімнатна в Києві до 20 тисяч');
});

it('cancels, and the next message is not a description', function () {
    $draft = SearchDraft::factory()->create(['user_id' => $this->user->id]);

    pressUnderDraft("draft:cancel:{$draft->id}")->assertReply('editMessageText', ['text' => __('draft.canceled')], 1);
    tell(DESCRIPTION)->assertReplyText(__('bot.hint.create_search'));

    expect(SearchDraft::count())->toBe(0);
});

it('does not let anyone touch the draft of another person', function (string $action) {
    $draft = SearchDraft::factory()->create(['user_id' => $this->user->id, 'text' => DESCRIPTION]);
    User::factory()->create(['telegram_id' => 666]);

    pressUnderDraft("draft:{$action}:{$draft->id}", telegramId: 666)
        ->assertCalled('editMessageText', 0)
        ->assertReply('answerCallbackQuery', ['text' => 'Цього опису вже немає'], 0);

    expect($draft->fresh()?->text)->toBe(DESCRIPTION);
})->with(['rewrite', 'cancel']);

it('shows the search instead of creating a second one', function () {
    Search::factory()->for($this->user)->create();

    tell('Створити пошук')->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>'));

    expect(SearchDraft::count())->toBe(0);
});

it('never keeps two drafts of one person', function () {
    SearchDraft::factory(2)->create(['user_id' => $this->user->id]);
})->throws(UniqueConstraintViolationException::class);
