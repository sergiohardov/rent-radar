<?php

use App\Contracts\DescriptionReader;
use App\Enums\SourceName;
use App\Exceptions\ModelFailed;
use App\Models\City;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Testing\FakeNutgram;
use SergiX44\Nutgram\Testing\RequestData;
use Tests\Fakes\FakeDescriptionReader;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * DIM.RIA answers from the saved responses in tests/Fixtures/dimria: the given
 * search page first, an empty page after it. Of the 20 ids in the saved search
 * three have saved cards; the rest answer 404, as listings removed meanwhile.
 *
 * @param  array<string, mixed>|null  $search
 */
function fakeDimRia(?array $search = null): void
{
    $search ??= json_decode(file_get_contents(__DIR__.'/Fixtures/dimria/search-odesa-rent-page-0.json'), true);

    Http::fake(function (Request $request) use ($search) {
        if (str_contains($request->url(), '/node/searchEngine/v2/')) {
            return Http::response($request['page'] === 0 ? $search : ['count' => 0, 'items' => []]);
        }

        $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $card = __DIR__."/Fixtures/dimria/realty-{$id}.json";

        return is_file($card) ? Http::response(file_get_contents($card)) : Http::response('Not Found', 404);
    });
}

/**
 * ЛУН answers with the saved page of tests/Fixtures/lun, an empty page after it.
 */
function fakeLun(): void
{
    Http::fake(fn (Request $request) => $request['page'] === 1
        ? Http::response(file_get_contents(__DIR__.'/Fixtures/lun/realties-odesa.json'))
        : Http::response(['data' => []]));
}

/**
 * OLX answers with the saved page of tests/Fixtures/olx: a paid listing and two others. There is no next page.
 */
function fakeOlx(): void
{
    Http::fake(['www.olx.ua/*' => Http::response(file_get_contents(__DIR__.'/Fixtures/olx/offers-odesa.json'))]);
}

/**
 * A person writes to the bot or presses a button of the menu: for Telegram it is the same.
 *
 * @param  string|array<string, mixed>  $message  a text, or a photo and the like as Telegram describes it
 */
function say(string|array $message, int $telegramId = 1, ChatType $chat = ChatType::PRIVATE): FakeNutgram
{
    return app(Nutgram::class)->hearMessage([
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'chat' => ['id' => $telegramId, 'type' => $chat->value],
        ...(is_string($message) ? ['text' => $message] : $message),
    ])->reply();
}

/**
 * A person presses a button under the message about their draft, and when there is none, under the message 77.
 */
function press(string $button, int $telegramId = 1, ?FakeNutgram $bot = null, ?int $messageId = null): FakeNutgram
{
    $messageId ??= SearchDraft::value('telegram_message_id') ?? 77;

    return ($bot ?? app(Nutgram::class))->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'from' => ['id' => $telegramId, 'first_name' => 'Олена'],
        'message' => ['message_id' => $messageId, 'date' => 1, 'chat' => ['id' => $telegramId, 'type' => 'private']],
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

/**
 * The model will understand descriptions like this, one after another.
 */
function modelUnderstands(Description|ModelFailed ...$results): FakeDescriptionReader
{
    app()->instance(DescriptionReader::class, $reader = new FakeDescriptionReader(...$results));

    return $reader;
}

/**
 * A city where the bot can search: a site is read there.
 */
function cityWithFeed(string $name): City
{
    $city = City::factory()->create(['name' => $name]);
    $city->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);

    return $city;
}

/**
 * Telegram gives these answers in turn, then agrees to everything. An exception is what happens instead of an answer.
 */
function telegramAnswers(Response|Throwable ...$responses): FakeNutgram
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
