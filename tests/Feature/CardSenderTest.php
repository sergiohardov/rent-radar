<?php

use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\User;
use App\Telegram\BotBlocked;
use App\Telegram\CardSender;
use App\Telegram\ListingCard;
use App\Telegram\TooManyMessages;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * Telegram gives these answers in turn, then agrees to everything.
 */
function telegramAnswers(Response ...$responses): FakeNutgram
{
    $bot = Nutgram::fake(responses: $responses);
    app()->instance(Nutgram::class, $bot);

    return $bot;
}

/**
 * @param  array<string, int>  $parameters
 */
function refusal(int $code, string $description, array $parameters = []): Response
{
    return new Response($code, body: json_encode(['ok' => false, 'error_code' => $code, 'description' => $description, 'parameters' => $parameters]));
}

/**
 * @param  array<string, mixed>  $listing
 */
function decisionFor(int $telegramId, array $listing = []): Decision
{
    return Decision::factory()
        ->for(Search::factory()->for(User::factory()->state(['telegram_id' => $telegramId])))
        ->for(Listing::factory()->state($listing))
        ->create();
}

it('sends the main photo with the text and a link to the owner of the search', function () {
    $bot = telegramAnswers(new Response(body: json_encode(['ok' => true, 'result' => [
        'message_id' => 77, 'date' => 0, 'chat' => ['id' => 555, 'type' => 'private'],
    ]])));
    $decision = decisionFor(555);

    expect(app(CardSender::class)->send($decision))->toBe(77);

    $bot->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertReply('sendPhoto', [
            'chat_id' => 555,
            'photo' => 'https://cdn.riastatic.com/photos/1.jpg',
            'parse_mode' => 'HTML',
            'caption' => app(ListingCard::class)->text($decision),
            'reply_markup' => json_encode(['inline_keyboard' => [[
                ['text' => 'Відкрити на DIM.RIA', 'url' => $decision->listing->url],
                ['text' => 'Більше фото', 'callback_data' => "photos:{$decision->id}"],
            ]]]),
        ], 0);
});

it('offers more photos only when there are more', function () {
    $bot = telegramAnswers();
    $decision = decisionFor(555, ['photo_urls' => ['https://cdn.riastatic.com/photos/1.jpg']]);

    app(CardSender::class)->send($decision);

    $bot->assertReply('sendPhoto', ['reply_markup' => json_encode(['inline_keyboard' => [[
        ['text' => 'Відкрити на DIM.RIA', 'url' => $decision->listing->url],
    ]]])], 0);
});

it('sends the text alone when there is no photo', function () {
    $bot = telegramAnswers();

    app(CardSender::class)->send(decisionFor(555, ['photo_urls' => []]));

    $bot->assertCalled('sendPhoto', 0)->assertCalled('sendMessage');
});

it('sends the text alone when Telegram cannot take the photo', function () {
    Exceptions::fake();
    $bot = telegramAnswers(refusal(400, 'Bad Request: failed to get HTTP URL content'));

    app(CardSender::class)->send(decisionFor(555));

    $bot->assertCalled('sendPhoto')->assertCalled('sendMessage');
    Exceptions::assertReported(TelegramException::class);
});

it('tells that the bot is blocked', function () {
    $bot = telegramAnswers(refusal(403, 'Forbidden: bot was blocked by the user'));

    expect(fn () => app(CardSender::class)->send(decisionFor(555)))->toThrow(BotBlocked::class);

    $bot->assertCalled('sendMessage', 0);
});

it('tells how long Telegram asks to wait', function () {
    $bot = telegramAnswers(refusal(429, 'Too Many Requests: retry after 5', ['retry_after' => 5]));

    expect(fn () => app(CardSender::class)->send(decisionFor(555)))
        ->toThrow(fn (TooManyMessages $e) => expect($e->retryAfter)->toBe(5));

    $bot->assertCalled('sendMessage', 0);
});

it('does not hide any other failure behind a text', function () {
    $bot = telegramAnswers(refusal(500, 'Internal Server Error'));

    expect(fn () => app(CardSender::class)->send(decisionFor(555)))->toThrow(TelegramException::class);

    $bot->assertCalled('sendMessage', 0);
});

it('waits a second between two cards in one chat, but not between chats', function () {
    Sleep::fake();
    $this->freezeTime();
    telegramAnswers();
    $first = decisionFor(555);
    $second = Decision::factory()->for($first->search)->create();

    // resolved each time, as the queue does for every job
    app(CardSender::class)->send($first);
    app(CardSender::class)->send(decisionFor(777));
    Sleep::assertNeverSlept();

    app(CardSender::class)->send($second);
    Sleep::assertSequence([Sleep::for(1000)->milliseconds()]);
});

it('is silent at night in Kyiv', function (string $utc, bool $silent) {
    $this->travelTo($utc);
    $bot = telegramAnswers();

    app(CardSender::class)->send(decisionFor(555));

    $bot->assertReply('sendPhoto', ['disable_notification' => $silent], 0);
})->with([
    // Kyiv is two hours ahead in winter and three in summer
    'winter, 22:59' => ['2026-12-22 20:59:00', false],
    'winter, 23:00' => ['2026-12-22 21:00:00', true],
    'winter, 07:59' => ['2026-12-22 05:59:00', true],
    'winter, 08:00' => ['2026-12-22 06:00:00', false],
    'summer, 23:00' => ['2027-07-01 20:00:00', true],
]);
