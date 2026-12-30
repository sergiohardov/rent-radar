<?php

use App\Exceptions\ModelFailed;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use Tests\Fakes\FakeDescriptionReader;

// All the talk about a search is one message of the bot: a new one takes the place of the last

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_id' => 1]);
    $this->odesa = cityWithFeed('Одеса');
    // The bot has shown how it understood, in the message 100
    $this->shown = fn (array $attributes = []): SearchDraft => SearchDraft::factory()->create([
        'user_id' => $this->user->id, 'text' => 'Двушка в Одессе до 15к', 'city_id' => $this->odesa->id,
        'description' => FakeDescriptionReader::description(priceMax: 15000, roomsMin: 2, roomsMax: 2),
        'telegram_message_id' => 100, ...$attributes,
    ]);
});

it('sends the new summary and deletes the one before', function () {
    ($this->shown)();
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000, roomsMin: 2, roomsMax: 2));

    // sent first: if Telegram fails here, the person still has the old one
    say('до 17')
        ->assertReply('sendMessage', index: 1)
        // the old one is gone, so the new one says what is different
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), "<b>Зміни:</b>\n• Ціна: до 15 000 грн → до 17 000 грн\n\n<b>Зрозумів так</b>"), 1)
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => 100], 2);

    expect(SearchDraft::sole()->telegram_message_id)->not->toBeNull()->not->toBe(100);
});

it('does the same for a point on the map', function () {
    ($this->shown)();

    say(['location' => ['latitude' => 46.43, 'longitude' => 30.76]])
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), "<b>Зміни:</b>\n• Місця: усе місто → точка на карті"), 0)
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => 100], 1);
});

it('deletes the question when it is answered', function () {
    say('Створити пошук')->assertCalled('deleteMessage', 0);
    $question = SearchDraft::sole()->telegram_message_id;
    modelUnderstands(FakeDescriptionReader::description(priceMax: 15000));

    say('Квартира в Одессе до 15к')
        ->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), '<b>Зрозумів так</b>'), 1)
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => $question], 2);
});

it('leaves the summary when the answer is only about the last message', function (Closure $write) {
    ($this->shown)();

    $write()->assertCalled('sendMessage', 1)->assertCalled('deleteMessage', 0);

    // "confirm" is under it too, and the person must see what they confirm
    expect(SearchDraft::sole()->telegram_message_id)->toBe(100);
})->with([
    'a photo' => fn () => say(['photo' => []]),
    'too long' => fn () => say(str_repeat('а', 1001)),
    'the model is down' => function () {
        modelUnderstands(new ModelFailed('Down.'));

        return say('до 17');
    },
]);

it('goes on in the message whose button was pressed', function (string $button) {
    $draft = ($this->shown)();

    // "I read only text" has the same buttons, and it is below the summary
    press(sprintf($button, $draft->id, $draft->version()), messageId: 105)
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => 100], 1)
        ->assertReply('editMessageText', ['chat_id' => 1, 'message_id' => 105], 2);

    expect(SearchDraft::first()->telegram_message_id ?? null)->toBe(str_contains($button, 'edit') ? 105 : null);
})->with(['draft:edit:%d', 'draft:confirm:%d:%s', 'draft:cancel:%d']);

it('deletes nothing while the person presses the buttons of one message', function () {
    $draft = ($this->shown)();

    press("draft:edit:{$draft->id}", messageId: 100)->assertCalled('deleteMessage', 0);
    press("draft:rooms:{$draft->id}:3", messageId: 100)->assertCalled('deleteMessage', 0);
});

it('takes the message with "my search" for the change of it', function () {
    $search = Search::factory()->for($this->user)->for($this->odesa)->create(['text' => 'Двушка в Одессе', 'price_max' => 15000]);

    press("search:change:{$search->id}", messageId: 90)->assertCalled('deleteMessage', 0);
    expect(SearchDraft::sole()->telegram_message_id)->toBe(90);

    // "my search" was asked for once more, and "change" is pressed there
    press("search:change:{$search->id}", messageId: 95)
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => 90], 1);
    expect(SearchDraft::sole()->telegram_message_id)->toBe(95);
});

it('goes on when Telegram does not delete the message', function () {
    Exceptions::fake();
    ($this->shown)();
    modelUnderstands(FakeDescriptionReader::description(priceMax: 17000));
    $ok = fn (mixed $result) => new Response(body: json_encode(['ok' => true, 'result' => $result]));
    $bot = Nutgram::fake(responses: [
        $ok(true),
        $ok(['message_id' => 101, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private']]),
        // It is older than two days, or the person has deleted it
        new Response(400, body: json_encode(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: message can't be deleted"])),
    ], config: new Configuration(container: app()));
    require base_path('routes/telegram.php');

    $bot->hearMessage(['from' => ['id' => 1, 'first_name' => 'Олена'], 'chat' => ['id' => 1, 'type' => 'private'], 'text' => 'до 17'])
        ->reply()
        ->assertReply('deleteMessage', ['chat_id' => 1, 'message_id' => 100], 2);

    Exceptions::assertNothingReported();
    expect(SearchDraft::sole())->telegram_message_id->toBe(101)->description->priceMax->toBe(17000);
});
