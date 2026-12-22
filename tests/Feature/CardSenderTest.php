<?php

use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\User;
use App\Telegram\CardSender;
use App\Telegram\ListingCard;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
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

function refusal(int $code, string $description): Response
{
    return new Response($code, body: json_encode(['ok' => false, 'error_code' => $code, 'description' => $description]));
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
            ]]]),
        ], 0);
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

it('does not hide any other refusal behind a text', function () {
    $bot = telegramAnswers(refusal(429, 'Too Many Requests: retry after 5'));

    expect(fn () => app(CardSender::class)->send(decisionFor(555)))->toThrow(TelegramException::class);

    $bot->assertCalled('sendMessage', 0);
});
