<?php

use App\Matching\SearchStatus;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;
use SergiX44\Nutgram\Testing\RequestData;

/**
 * A person with this Telegram id presses a button under "my search".
 */
function press(string $button, int $telegramId = 1, ?FakeNutgram $bot = null): FakeNutgram
{
    return ($bot ?? app(Nutgram::class))->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => $telegramId, 'type' => 'private']],
        'data' => $button,
    ])->reply();
}

/**
 * @return array<string, string> what is written on a button => what it sends
 */
function buttonsIn(RequestData $request): array
{
    $markup = $request->getRaw('reply_markup') ?? [];
    // Nutgram sends an edited message as a form, there the buttons are a JSON string
    $markup = is_string($markup) ? json_decode($markup, true) : $markup;

    return collect($markup['inline_keyboard'] ?? [])
        ->flatten(1)
        ->pluck('callback_data', 'text')
        ->all();
}

beforeEach(function () {
    $this->search = Search::factory()->for(User::factory()->state(['telegram_id' => 1]))->create();
    $this->id = $this->search->id;
});

it('offers to change, to pause and to delete an active search', function () {
    app(Nutgram::class)->hearMessage([
        'text' => 'Мій пошук',
        'from' => ['id' => 1, 'first_name' => 'Олена'],
        'chat' => ['id' => 1, 'type' => 'private'],
    ])->reply()->assertRaw(fn ($request) => buttonsIn($request) === [
        'Змінити' => "search:change:{$this->id}",
        'Поставити на паузу' => "search:pause:{$this->id}",
        'Видалити' => "search:delete:{$this->id}",
    ]);
});

it('pauses the search and changes the same message', function () {
    press("search:pause:{$this->id}")
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('editMessageText', ['chat_id' => 1, 'message_id' => 77], 1)
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Пошук на паузі</b>')
            && array_keys(buttonsIn($request)) === ['Змінити', 'Відновити', 'Видалити'], 1);

    expect($this->search->refresh()->status)->toBe(SearchStatus::Paused);
});

it('resumes the search', function () {
    $this->search->update(['status' => SearchStatus::Paused]);

    press("search:resume:{$this->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>')
            && array_keys(buttonsIn($request)) === ['Змінити', 'Поставити на паузу', 'Видалити'], 1);

    expect($this->search->refresh()->status)->toBe(SearchStatus::Active);
});

it('asks before it deletes', function () {
    press("search:delete:{$this->id}")
        ->assertReply('editMessageText', ['text' => __('search.delete')], 1)
        ->assertRaw(fn ($request) => buttonsIn($request) === [
            'Так, видалити' => "search:delete-yes:{$this->id}",
            'Скасувати' => "search:delete-no:{$this->id}",
        ], 1);

    expect($this->search->fresh())->not->toBeNull();
});

it('deletes the search with its wishes and decisions, the listings and the questions stay', function () {
    SearchCriterion::factory()->create(['search_id' => $this->id]);
    Decision::factory()->for($this->search)->create();

    press("search:delete-yes:{$this->id}")
        ->assertReply('editMessageText', ['text' => 'Пошук видалено.'], 1)
        ->assertRaw(fn ($request) => buttonsIn($request) === [], 1)
        // the menu does not offer the deleted search any more
        ->assertRaw(fn ($request) => $request->getRaw('reply_markup')['keyboard'][0][0]['text'] === 'Створити пошук', 2);

    expect(Search::count())->toBe(0)
        ->and(SearchCriterion::count())->toBe(0)
        ->and(Decision::count())->toBe(0)
        ->and(Listing::count())->toBe(1)
        ->and(Criterion::count())->toBe(1);
});

it('shows the search again when the person changes their mind', function () {
    press("search:delete-no:{$this->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>')
            && array_keys(buttonsIn($request)) === ['Змінити', 'Поставити на паузу', 'Видалити'], 1);

    expect($this->search->fresh())->not->toBeNull();
});

it('does not let anyone touch the search of another person', function (string $action) {
    User::factory()->create(['telegram_id' => 666]);

    press("search:{$action}:{$this->id}", telegramId: 666)
        ->assertCalled('editMessageText', 0)
        ->assertReply('answerCallbackQuery', ['text' => 'Цього пошуку вже немає'], 0);

    expect($this->search->fresh()?->status)->toBe(SearchStatus::Active);
})->with(['change', 'pause', 'resume', 'delete', 'delete-yes', 'delete-no']);

it('answers when the search is no longer there', function (string $id) {
    press("search:pause:{$id}")->assertReply('answerCallbackQuery', ['text' => 'Цього пошуку вже немає'], 0);
})->with(['deleted' => '999999', 'made up' => 'abc']);

it('takes a second quick press calmly', function () {
    Exceptions::fake();
    // The first answer is for the button, the second one for the message
    $bot = Nutgram::fake(responses: [
        new Response(body: json_encode(['ok' => true, 'result' => true])),
        new Response(400, body: json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message is not modified: specified new message content is exactly the same'])),
    ], config: new Configuration(container: app()));
    require base_path('routes/telegram.php');

    press("search:pause:{$this->id}", bot: $bot);

    Exceptions::assertNothingReported();
    expect($this->search->refresh()->status)->toBe(SearchStatus::Paused);
});
