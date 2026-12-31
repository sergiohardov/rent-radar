<?php

use App\Enums\SourceName;
use App\Models\City;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Listings\CheckCards;
use App\Services\Listings\StoreListing;
use App\Services\Sources\DimRia\DimRiaSource;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as TelegramRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SergiX44\Nutgram\Nutgram;

// Telegram cannot be reached for a while. Everything else goes on as it does by cron: the queue, the reading
// of the cards and the check of the health

beforeEach(function () {
    config(['queue.default' => 'database']);
    Sleep::fake();
    $this->travelTo('2026-12-31 10:03:00');
    $this->city = City::factory()->create();
    $feed = $this->city->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12]]);
    $feed->forceFill(['baseline_at' => now()->subDay(), 'last_success_at' => now()])->save();
    Search::factory()->for($this->city)->create(['started_at' => now()->subHour(), 'price_max' => 20000]);

    // What the site says now, by the number of the flat
    $this->site = [];
    Http::fake(function (Request $request) {
        $id = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));

        return Http::response(($this->site[$id] ?? []) + [
            'realty_id' => $id, 'city_id' => 12, 'realty_type_id' => 2, 'advert_type_id' => 3, 'price' => 15000,
            'currency_type' => 'грн', 'rooms_count' => 2, 'floor' => 3, 'floors_count' => 9, 'total_square_meters' => 50,
            'publishing_date' => '2026-12-31 12:00:00', 'photos' => ['1' => ['file' => 'dom/photo/1.jpg']],
        ]);
    });
    // A new flat, as the bot meets it: first the number, then the card
    $this->arrives = function (int $id) use ($feed): void {
        $flat = Listing::factory()->for($this->city)->create(['external_id' => (string) $id, 'status' => 'pending', 'last_checked_at' => null]);
        app(StoreListing::class)->checked($feed, $flat, app(DimRiaSource::class)->check($id, 12, seconds: 5));
    };

    // The flats in the messages Telegram has sent, and how many minutes after it came back
    $this->cards = [];
    // What it answers until then. When it sends the card all the same, the person gets a copy
    $this->telegramIsDown = function (int $minutes, Closure $answer, bool $sends = false): void {
        $this->back = now()->addMinutes($minutes);
        $bot = Nutgram::fake();
        (function (callable $answer) {
            $next = function ($request) use (&$next, $answer) {
                $this->mockHandler->append($next);

                return $answer($request);
            };
            $this->mockHandler->append($next);
        })->call($bot, function ($request) use ($answer, $sends) {
            $isDown = now()->lt($this->back);
            if (! $isDown || $sends) {
                preg_match('/realty-(\d+)/', urldecode((string) $request->getBody()), $flat);
                $this->cards[] = [(int) $flat[1], (int) $this->back->diffInMinutes(now())];
            }

            return $isDown ? $answer() : new Response(body: json_encode(['ok' => true, 'result' => ['message_id' => 1, 'date' => 0, 'chat' => ['id' => 1, 'type' => 'private']]]));
        });
        app()->instance(Nutgram::class, $bot);
    };
    $this->pass = function (int $minutes): void {
        foreach (range(1, $minutes) as $minute) {
            app(CheckCards::class)->run(SourceName::DimRia, now()->addSeconds(30));
            if (now()->minute % 10 === 0) {
                $this->artisan('health:check');
            }
            $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1000]);
            $this->travel(1)->minutes();
        }
    };
});

it('loses no card and sends none twice', function (string $trouble, int $minutes) {
    $answer = fn () => match ($trouble) {
        'cannot be reached' => new ConnectException('Could not connect', new TelegramRequest('POST', 'sendPhoto')),
        'does not answer' => new NetworkTimeoutException('Operation timed out', new TelegramRequest('POST', 'sendPhoto')),
        'answers with an error' => refusal(502, 'Bad Gateway'),
    };
    ($this->telegramIsDown)($minutes, $answer);
    foreach (range(1, 5) as $flat) {
        ($this->arrives)($flat);
        ($this->pass)(intdiv($minutes, 5));
    }

    // Where nobody knows whether a card has come, the bot is in no hurry
    ($this->pass)(75);

    $flats = array_column($this->cards, 0);
    sort($flats);
    expect($flats)->toBe([1, 2, 3, 4, 5])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['cannot be reached', 'does not answer', 'answers with an error'])->with(['ten minutes' => 10, 'half an hour' => 30, 'two hours' => 120]);

it('sends the cards soon after Telegram can be reached again', function () {
    ($this->telegramIsDown)(60, fn () => new ConnectException('Could not connect', new TelegramRequest('POST', 'sendPhoto')));
    array_map($this->arrives, [1, 2, 3]);

    ($this->pass)(75);

    // Five minutes at most between the tries, and one more when the card has to be read again
    expect($this->cards)->toHaveCount(3)
        ->and(max(array_column($this->cards, 1)))->toBeLessThanOrEqual(7);
});

it('gives up after a few copies when Telegram sends a card but never says so', function () {
    ($this->telegramIsDown)(24 * 60, fn () => refusal(504, 'Gateway Timeout'), sends: true);
    ($this->arrives)(1);

    ($this->pass)(7 * 60);

    // Ten in four hours, and one more after health:check. Then the admin is told
    expect($this->cards)->toHaveCount(11)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('does not send what is no longer true when Telegram is back', function () {
    ($this->telegramIsDown)(30, fn () => new ConnectException('Could not connect', new TelegramRequest('POST', 'sendPhoto')));
    array_map($this->arrives, [1, 2, 3]);
    ($this->pass)(5);
    $this->site = [1 => ['price' => 30000], 2 => ['is_delete' => 1]];

    ($this->pass)(40);

    expect(array_column($this->cards, 0))->toBe([3]);
});
