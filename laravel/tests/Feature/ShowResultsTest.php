<?php

use App\Contracts\CardSender;
use App\Enums\SearchStatus;
use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Jobs\ShowResults;
use App\Jobs\TellResults;
use App\Models\City;
use App\Models\Listing;
use App\Models\Search;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardSender;

// A search looks through the listings of the city by five, and says what it has found

const COLLECTING = 'Зараз збираю оголошення в цьому місті, це може тривати кілька годин. Що підходить, надсилатиму одразу.';
const NOTHING = 'Нових варіантів за цими умовами зараз немає. Щойно з’являться, надішлю їх сюди.';

beforeEach(function () {
    $this->freezeSecond();
    app()->instance(CardSender::class, $this->sender = new FakeCardSender);
    $this->city = City::factory()->create();
    $this->site = function (SourceName $source = SourceName::DimRia, bool $isRead = true) {
        $feed = $this->city->feeds()->create(['source' => $source, 'params' => []]);
        $feed->forceFill(['baseline_at' => $isRead ? now()->subDay() : null])->save();
    };
    $this->search = Search::factory()->for($this->city)->for(User::factory()->state(['telegram_id' => 1]))
        ->create(['started_at' => now(), 'remaining' => ShowResults::PAGE]);
    $this->flats = fn (int $count, array $columns = []) => Listing::factory($count)->for($this->city)
        ->create(['status' => 'active', 'last_checked_at' => now(), ...$columns]);
    // The messages of the bot after a page
    $this->show = function (): array {
        $bot = telegramAnswers();
        ShowResults::dispatch($this->search->id);

        return array_map(fn (array $call) => json_decode((string) $call['request']->getBody(), true)['text'], $bot->getRequestHistory());
    };
});

it('says how many there are and offers the rest', function () {
    ($this->site)();
    ($this->flats)(7);

    expect(($this->show)())->toBe(['За основними умовами знайдено квартир — 7. Надішлю до п’яти після перевірки побажань.'])
        ->and($this->sender->sent)->toHaveCount(5)
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('does not promise flats when there are none', function () {
    ($this->site)();

    expect(($this->show)())->toBe([NOTHING])
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('takes a city that has not been read for days for one it still collects', function () {
    ($this->site)();
    $old = ($this->flats)(3, ['last_checked_at' => now()->subDays(3)]);

    // nothing to show yet, and the page is not over
    expect(($this->show)())->toBe([])
        ->and($this->search->refresh()->remaining)->toBe(5);

    $old[0]->update(['last_checked_at' => now()]);
    expect(($this->show)()[0])->toContain('Ще збираю оголошення в цьому місті.')
        ->and($this->sender->sent)->toHaveCount(1)
        ->and($this->search->refresh()->remaining)->toBe(4);
});

it('does not wait for a card that cannot be read', function () {
    ($this->site)();
    ($this->flats)(1, ['status' => 'pending', 'last_checked_at' => null, 'check_failures' => 3]);

    expect(($this->show)())->toBe([NOTHING]);
});

it('ends the page where the bot keeps no listings of the city', function () {
    ($this->site)(SourceName::Olx, isRead: false);

    expect(($this->show)())->toBe([NOTHING])
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('tells at once that the city is still being read', function (string $button, SearchStatus $status, int $index) {
    ($this->site)(isRead: false);
    $this->search->update(['status' => $status]);

    press("search:{$button}:{$this->search->id}")->assertReply('sendMessage', ['text' => COLLECTING], $index);
})->with([
    'more' => ['more', SearchStatus::Active, 1],
    'resume' => ['resume', SearchStatus::Paused, 2],
]);

it('tries only the message again when Telegram fails', function () {
    Queue::fake();
    ($this->site)();
    ($this->flats)(7);
    app()->call([new ShowResults($this->search->id), 'handle']);
    $message = Queue::pushed(TellResults::class)->sole();
    Queue::assertPushed(MatchListing::class, 5);

    $job = $message->withFakeQueueInteractions();
    $job->handle(telegramAnswers(refusal(429, 'Too Many Requests', ['retry_after' => 17])));
    $job->assertReleased(17);

    $bot = telegramAnswers();
    $job->handle($bot);
    $bot->assertRaw(fn ($request) => str_contains($request->getRaw('text'), 'знайдено квартир — 7')
        && buttonsIn($request) === ['Ще' => "search:more:{$this->search->id}"]);
});

it('remembers that the bot is blocked', function () {
    $job = new TellResults($this->search, 7, isCollecting: false);

    $job->handle(telegramAnswers(refusal(403, 'Forbidden: bot was blocked by the user')));

    expect($this->search->user->refresh()->bot_blocked_at)->not->toBeNull();
});
