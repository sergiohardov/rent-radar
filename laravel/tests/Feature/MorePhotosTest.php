<?php

use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * A person with this Telegram id presses "more photos" under the card.
 */
function askForPhotos(int $telegramId, int|string $decisionId, ?FakeNutgram $bot = null): FakeNutgram
{
    return ($bot ?? app(Nutgram::class))->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'message' => ['message_id' => 77, 'date' => 1, 'chat' => ['id' => $telegramId, 'type' => 'private']],
        'data' => "photos:{$decisionId}",
    ])->reply();
}

function cardWithPhotos(int $count): Decision
{
    return Decision::factory()
        ->for(Search::factory()->for(User::factory()->state(['telegram_id' => 555])))
        ->for(Listing::factory()->state([
            'photo_urls' => array_map(fn (int $i) => "https://cdn.riastatic.com/photos/{$i}.jpg", range(1, $count)),
        ]))
        ->create(['telegram_message_id' => 77]);
}

it('sends the photos that are not in the card as a reply to it', function () {
    askForPhotos(555, cardWithPhotos(5)->id)
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('sendMediaGroup', ['chat_id' => 555], 1)
        ->assertRaw(function ($request) {
            $photos = json_decode($request->getRaw('media') ?? '[]', true);

            return array_column($photos, 'media') === array_map(fn (int $i) => "https://cdn.riastatic.com/photos/{$i}.jpg", [2, 3, 4, 5])
                && json_decode($request->getRaw('reply_parameters'), true)['message_id'] === 77;
        }, 1);
});

it('sends as many photos as an album holds', function () {
    askForPhotos(555, cardWithPhotos(15)->id)
        ->assertRaw(fn ($request) => count(json_decode($request->getRaw('media') ?? '[]', true)) === 10, 1);
});

it('sends a single photo without an album', function () {
    askForPhotos(555, cardWithPhotos(2)->id)
        ->assertCalled('sendMediaGroup', 0)
        ->assertReply('sendPhoto', ['photo' => 'https://cdn.riastatic.com/photos/2.jpg'], 1);
});

it('gives photos only to the owner of the search', function () {
    User::factory()->create(['telegram_id' => 666]);

    askForPhotos(666, cardWithPhotos(5)->id)
        ->assertCalled('sendMediaGroup', 0)
        ->assertReply('answerCallbackQuery', ['text' => 'Цих фото вже немає'], 0);
});

it('answers when the card is no longer known', function (string $id) {
    askForPhotos(555, $id)->assertReply('answerCallbackQuery', ['text' => 'Цих фото вже немає'], 0);
})->with(['deleted' => '999', 'made up' => 'abc']);

it('says so when Telegram cannot take the photos', function () {
    Exceptions::fake();
    // The first answer is for the button, the second one for the album
    $bot = Nutgram::fake(responses: [
        new Response(body: json_encode(['ok' => true, 'result' => true])),
        new Response(400, body: json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: failed to get HTTP URL content'])),
    ], config: new Configuration(container: app()));
    require base_path('routes/telegram.php');

    askForPhotos(555, cardWithPhotos(5)->id, $bot)
        ->assertReply('sendMessage', ['text' => 'Не вдалося завантажити фото. Їх видно в оголошенні на DIM.RIA.'], 2);

    Exceptions::assertReported(TelegramException::class);
});
