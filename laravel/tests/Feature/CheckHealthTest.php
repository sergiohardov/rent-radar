<?php

use App\Enums\SourceName;
use App\Exceptions\TelegramDown;
use App\Jobs\AnswerWishes;
use App\Jobs\MatchListing;
use App\Jobs\SendCard;
use App\Mail\HealthMail;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Models\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fakes\FakeCardSender;

beforeEach(function () {
    Mail::fake();
    Settings::current()->fill(['technical_email' => 'tech@example.com'])->save();
    $this->city = City::factory()->create(['name' => 'Одеса']);
    Search::factory()->for($this->city)->create();
    $this->feed = $this->city->feeds()->create(['source' => SourceName::Olx, 'params' => []]);
    $this->state = fn (array $columns) => $this->feed->forceFill($columns)->save();
    ($this->state)(['last_success_at' => now()]);
    $this->listing = Listing::factory()->for($this->city)->create();
    $this->failed = fn (string $class) => DB::table('failed_jobs')->insert([
        'uuid' => $uuid = (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'exception' => 'x', 'failed_at' => now(),
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => $class, 'data' => ['commandName' => $class, 'command' => serialize(new MatchListing($this->listing))]]),
    ]);
    $this->letters = fn () => Mail::queued(HealthMail::class)->map(fn (HealthMail $mail) => implode("\n", $mail->troubles))->all();
});

it('is quiet when all is well', function () {
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx]);
    // one failure is usual
    ($this->state)(['failures' => 1]);

    $this->artisan('health:check')->assertSuccessful();

    Mail::assertNothingQueued();
});

it('writes once a day about a site that does not answer', function () {
    ($this->state)(['failures' => 12, 'last_error' => 'RequestException: 403', 'last_success_at' => now()->subHours(2)]);

    $this->artisan('health:check');
    $this->artisan('health:check');
    expect(($this->letters)())->toBe(['OLX, Одеса: сайт не відповідає, збоїв поспіль: 12. Остання помилка: RequestException: 403']);

    $this->travel(25)->hours();
    $this->artisan('health:check');
    expect(($this->letters)())->toHaveCount(2);
});

it('writes again when the site has worked in between', function () {
    $broken = ['failures' => 5, 'last_success_at' => now()->subHours(2)];
    ($this->state)($broken);
    $this->artisan('health:check');
    ($this->state)(['failures' => 0, 'last_success_at' => now()]);
    $this->artisan('health:check');
    ($this->state)($broken);
    $this->artisan('health:check');

    expect(($this->letters)())->toHaveCount(2);
});

it('notices a site that answers but gives nothing new', function () {
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx, 'created_at' => now()->subHours(25)]);
    // the others work, and that does not help
    Listing::factory()->for($this->city)->create(['source' => SourceName::DimRia]);

    $this->artisan('health:check');

    expect(($this->letters)()[0])->toContain('нових оголошень немає вже 24 годин');
});

it('does not worry about a card whose turn has just come', function () {
    ($this->state)(['baseline_at' => now()->subDays(5)]);
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx, 'status' => 'active', 'last_checked_at' => now()->subHours(25)]);

    $this->artisan('health:check');

    Mail::assertNothingQueued();
});

it('notices that the cards are not read in time', function (array $feed, array $card, int $letters) {
    ($this->state)(['baseline_at' => now()->subDays(5), ...$feed]);
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx, 'status' => 'active', 'last_checked_at' => now()->subHours(37), ...$card]);

    $this->artisan('health:check');

    expect(($this->letters)())->toHaveCount($letters);
})->with([
    'the queue is too long' => [[], [], 1],
    'after a break in the city everything is old' => [fn () => ['baseline_at' => now()->subHours(3)], [], 0],
    'one card is broken' => [[], ['check_failures' => 8], 0],
]);

it('writes about the cards and the list of one site apart', function () {
    ($this->state)(['card_failures' => 5, 'last_error' => 'RuntimeException: Incomplete card']);
    $this->artisan('health:check');
    expect(($this->letters)())->toBe(['OLX, Одеса: оголошення не читаються, збоїв поспіль: 5. Остання помилка: RuntimeException: Incomplete card']);

    // the list stops working too
    ($this->state)(['failures' => 12, 'last_error' => 'RequestException: 403', 'last_success_at' => now()->subHours(2)]);
    $this->artisan('health:check');
    expect(($this->letters)()[1])->toContain('сайт не відповідає');

    // the cards work again, so the next trouble with them is a new one
    ($this->state)(['card_failures' => 0]);
    $this->artisan('health:check');
    ($this->state)(['card_failures' => 5]);
    $this->artisan('health:check');
    expect(($this->letters)())->toHaveCount(3);
});

it('does not worry about a site nobody needs now', function (Closure $change) {
    ($this->state)(['failures' => 12, 'last_success_at' => null]);
    $change->call($this);

    $this->artisan('health:check');

    Mail::assertNothingQueued();
})->with([
    'turned off' => [fn () => ($this->state)(['enabled' => false])],
    'no searches in the city' => [fn () => Search::query()->update(['status' => 'paused'])],
]);

it('tries a failed job once more, and then writes', function () {
    config(['queue.default' => 'database']);
    ($this->failed)(MatchListing::class);

    $this->artisan('health:check');
    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(($this->letters)())->toBe([]);

    // it fails again, under the same number
    $uuid = json_decode(DB::table('jobs')->value('payload'), true)['uuid'];
    ($this->failed)(MatchListing::class);
    DB::table('failed_jobs')->update(['uuid' => $uuid]);
    $this->artisan('health:check');
    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(($this->letters)()[0])->toContain('не виконалися й після повтору: 1');
});

it('leaves a job that has already done without the answer', function () {
    config(['queue.default' => 'database']);
    ($this->failed)(AnswerWishes::class);

    $this->artisan('health:check');

    expect(DB::table('jobs')->count())->toBe(0);
    Mail::assertNothingQueued();
});

it('says in the letter where to look', function () {
    $letter = new HealthMail(['OLX: сайт не відповідає <403>']);

    $letter->assertSeeInText('OLX: сайт не відповідає <403>');
    $letter->assertSeeInText('/admin/feeds');
});

describe('the queue', function () {
    beforeEach(function () {
        config(['queue.default' => 'database']);
        $this->sentAtOnce = fn () => Mail::sent(HealthMail::class)->map(fn (HealthMail $mail) => implode("\n", $mail->troubles))->all();
        MatchListing::dispatch($this->listing);
    });

    it('writes at once, past the queue, when a job waits too long', function () {
        $this->travel(12)->minutes();

        $this->artisan('health:check');
        $this->artisan('health:check');

        expect(($this->sentAtOnce)())->toBe(['Черга не встигає: найстаріша задача чекає вже 12 хв. Картки й відповіді приходять із запізненням.']);
        Mail::assertNothingQueued();
    });

    it('is quiet while the jobs wait a little, are being done or have their time later', function (Closure $change) {
        $this->travel(12)->minutes();
        DB::table('jobs')->update($change());

        $this->artisan('health:check');

        Mail::assertNothingOutgoing();
    })->with([
        'a little' => [fn () => ['available_at' => now()->subMinutes(9)->getTimestamp()]],
        'being done' => [fn () => ['reserved_at' => now()->getTimestamp()]],
        'later' => [fn () => ['available_at' => now()->addMinute()->getTimestamp()]],
    ]);
});

it('writes when the cards have waited for Telegram for an hour', function () {
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx]);
    $try = fn () => (new SendCard(Decision::factory()->create()))->withFakeQueueInteractions()->handle(new FakeCardSender(new TelegramDown));

    // The card is tried again and again, and one time is not enough to write
    foreach (range(0, 50, 10) as $minute) {
        $try();
        $this->artisan('health:check');
        $this->travel(10)->minutes();
    }
    expect(($this->letters)())->toBe([]);

    $this->artisan('health:check');
    $this->artisan('health:check');
    expect(($this->letters)())->toBe(['Telegram не приймає картки вже 60 хв. Вони чекають у черзі й підуть протягом години після того, як він запрацює.']);
});

it('forgets a failure of Telegram that was the only one', function () {
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx]);
    (new SendCard(Decision::factory()->create()))->withFakeQueueInteractions()->handle(new FakeCardSender(new TelegramDown));
    $this->travel(61)->minutes();

    $this->artisan('health:check');

    expect(($this->letters)())->toBe([]);
});

it('does not write when other cards have gone meanwhile', function () {
    Listing::factory()->for($this->city)->create(['source' => SourceName::Olx]);
    $try = fn (FakeCardSender $sender) => (new SendCard(Decision::factory()->create()))->withFakeQueueInteractions()->handle($sender);

    // Telegram cannot take one card, and that is not a Telegram that is down
    foreach (range(0, 60, 10) as $minute) {
        $try(new FakeCardSender(new TelegramDown(unanswered: 1)));
        $this->travel(5)->minutes();
        $try(new FakeCardSender);
        $this->artisan('health:check');
        $this->travel(5)->minutes();
    }

    expect(($this->letters)())->toBe([]);
});
