<?php

use App\Enums\SearchStatus;
use App\Enums\SourceName;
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

beforeEach(function () {
    $this->search = Search::factory()->for(User::factory()->state(['telegram_id' => 1]))->create();
    $this->id = $this->search->id;
});

it('offers to change, to pause and to delete an active search', function () {
    say('Мій пошук')->assertRaw(fn ($request) => buttonsIn($request) === [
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

it('clears only the unsent catalog decisions of the paused search', function () {
    $catalog = Decision::factory()->for($this->search)->for(Listing::factory()->state(['status' => 'active']))->create();
    $sent = Decision::factory()->for($this->search)->for(Listing::factory()->state(['status' => 'active']))->create(['sent_at' => now()]);
    $legacy = Decision::factory()->for($this->search)->create();
    $other = Decision::factory()->for($catalog->listing)->create();

    press("search:pause:{$this->id}");

    expect($catalog->fresh())->toBeNull()
        ->and($sent->fresh())->not->toBeNull()
        ->and($legacy->fresh())->not->toBeNull()
        ->and($other->fresh())->not->toBeNull();
});

it('resumes the search', function () {
    $this->search->update(['status' => SearchStatus::Paused]);

    press("search:resume:{$this->id}")
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Шукаю для вас квартиру</b>')
            && array_keys(buttonsIn($request)) === ['Ще', 'Змінити', 'Поставити на паузу', 'Видалити'], 1);

    expect($this->search->refresh()->status)->toBe(SearchStatus::Active);
});

it('says how long the city will be read', function (int $unread, string $answer) {
    $this->search->city->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);
    $this->search->city->feeds()->update(['baseline_at' => now()]);
    $listing = ['source' => SourceName::DimRia, 'city_id' => $this->search->city_id];
    Listing::factory()->count($unread)->create([...$listing, 'status' => 'pending']);
    // it is read, and this one cannot be
    Listing::factory()->create([...$listing, 'status' => 'active', 'last_checked_at' => now()]);
    Listing::factory()->create([...$listing, 'status' => 'pending', 'check_failures' => 3]);
    $this->search->update(['status' => SearchStatus::Paused]);

    press("search:resume:{$this->id}")->assertReply('sendMessage', ['text' => $answer], 2);
})->with([
    'read' => [0, 'Перевіряю, що є зараз. Відповім за кілька хвилин.'],
    'a few cards' => [3, 'Зараз збираю оголошення в цьому місті, це може тривати кілька хвилин. Що підходить, надсилатиму одразу.'],
    'more' => [101, 'Зараз збираю оголошення в цьому місті, це може тривати до години. Що підходить, надсилатиму одразу.'],
    'many' => [601, 'Зараз збираю оголошення в цьому місті, це може тривати кілька годин. Що підходить, надсилатиму одразу.'],
]);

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

it('queues one page for the owner and ignores repeated presses', function () {
    press("search:more:{$this->id}");
    press("search:more:{$this->id}");
    expect($this->search->refresh()->remaining)->toBe(5);
    press("search:pause:{$this->id}");
    press("search:more:{$this->id}");
    expect($this->search->refresh()->remaining)->toBe(0);
});
