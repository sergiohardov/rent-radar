<?php

use App\Enums\SearchStatus;
use App\Enums\SourceName;
use App\Jobs\ShowResults;
use App\Models\City;
use App\Models\Feed;
use App\Models\Search;
use App\Services\Sources\Olx\OlxSource;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fakes\FakeListingSource;

/**
 * A feed in a city where someone searches.
 *
 * @param  array<string, mixed>  $attributes
 */
function cityFeed(string $city, array $attributes = []): Feed
{
    $city = City::factory()->create(['name' => $city]);
    Search::factory()->for($city)->create();
    $feed = $city->feeds()->create(['source' => SourceName::Olx, 'params' => []]);
    $feed->forceFill($attributes)->save();

    return $feed;
}

beforeEach(function () {
    $this->freezeSecond();
    // The poll ends where the queue starts: matching and cards have their own tests
    Queue::fake();
});

it('polls the feeds whose time has come and leaves the rest', function () {
    Log::spy();
    app()->instance(OlxSource::class, FakeListingSource::newestFrom(3));
    $due = cityFeed('Одеса');
    $later = cityFeed('Київ', ['next_poll_at' => now()->addMinutes(3)]);
    $off = cityFeed('Львів', ['enabled' => false]);

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('Одеса, olx: 3 read, 3 new, complete')
        ->doesntExpectOutputToContain('Київ')
        ->doesntExpectOutputToContain('Львів')
        ->assertSuccessful();

    expect($due->refresh()->next_poll_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($later->refresh()->next_poll_at->equalTo(now()->addMinutes(3)))->toBeTrue()
        ->and($off->refresh()->next_poll_at)->toBeNull();

    // the scheduler throws the command output away, the log keeps it
    Log::shouldHaveReceived('info')->with('Poll Одеса, olx: 3 read, 3 new, complete')->once();
});

it('polls the most overdue first and leaves the rest for the next minute when time runs out', function () {
    // one listing takes the whole 30-second budget
    app()->instance(OlxSource::class, FakeListingSource::newestFrom(3, secondsEach: 31));
    $lately = cityFeed('Київ', ['next_poll_at' => now()->subMinute()]);
    $longAgo = cityFeed('Одеса', ['next_poll_at' => now()->subMinutes(10)]);

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('Одеса, olx: 1 read, 1 new, out of time')
        ->expectsOutputToContain('Out of time, left for the next minute: 1 feed')
        ->assertSuccessful();

    expect($longAgo->refresh()->next_poll_at->isFuture())->toBeTrue()
        ->and($lately->refresh()->next_poll_at->isPast())->toBeTrue();
});

it('goes on with the other feeds when one fails', function () {
    app()->instance(OlxSource::class, FakeListingSource::newestFrom(3));
    $broken = cityFeed('Одеса', ['params' => ['fail_at' => 0]]);
    $working = cityFeed('Київ');

    Log::spy();

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('Одеса, olx: 0 read, 0 new, failed: ConnectionException: cURL error 28')
        ->expectsOutputToContain('Київ, olx: 3 read, 3 new, complete')
        ->assertFailed();

    expect($broken->refresh()->failures)->toBe(1)
        ->and($working->refresh()->failures)->toBe(0);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_starts_with($message, 'Poll Одеса, olx: 0 read, 0 new, failed: ConnectionException'))->once();
});

it('does not read a city without active searches', function () {
    $site = FakeListingSource::newestFrom(3);
    app()->instance(OlxSource::class, $site);
    cityFeed('Одеса')->city->searches()->update(['status' => SearchStatus::Paused]);
    cityFeed('Київ')->city->searches()->delete();
    cityFeed('Львів')->city->searches()->sole()->user->markBotBlocked();

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('No feed is due.')
        ->assertSuccessful();

    expect($site->served)->toBe(0);
});

it('reads a city for two weeks after its last search, so that it does not begin anew when the person comes back', function () {
    $site = FakeListingSource::newestFrom(3);
    app()->instance(OlxSource::class, $site);
    $feed = cityFeed('Одеса');
    $feed->forceFill(['baseline_at' => $since = now()])->save();
    $this->artisan('feeds:poll')->assertSuccessful();
    $feed->city->searches()->delete();

    $this->travel(13)->days();
    $this->artisan('feeds:poll')->expectsOutputToContain('Одеса, olx: 3 read');
    expect($feed->refresh()->baseline_at->equalTo($since))->toBeTrue();

    $this->travel(2)->days();
    $this->artisan('feeds:poll')->expectsOutputToContain('No feed is due.');
    expect($feed->refresh()->baseline_at)->toBeNull();
});

it('reads a city while at least one of its searches is active', function () {
    app()->instance(OlxSource::class, FakeListingSource::newestFrom(3));
    Search::factory()->for(cityFeed('Одеса')->city)->create(['status' => SearchStatus::Paused]);

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('Одеса, olx: 3 read')
        ->assertSuccessful();
});

it('says when no feed is due', function () {
    cityFeed('Одеса', ['next_poll_at' => now()->addMinute()]);

    $this->artisan('feeds:poll')
        ->expectsOutputToContain('No feed is due.')
        ->assertSuccessful();
});

it('reads only the site it is asked for', function () {
    app()->instance(OlxSource::class, FakeListingSource::newestFrom(3));
    $olx = cityFeed('Одеса');
    $lun = $olx->city->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 1]]);

    $this->artisan('feeds:poll olx')
        ->expectsOutputToContain('Одеса, olx: 3 read')
        ->doesntExpectOutputToContain('lun')
        ->assertSuccessful();

    expect($lun->refresh()->next_poll_at)->toBeNull();
});

it('runs every minute for each site at the same time as the queue, one run of each at a time', function () {
    $events = collect(app(Schedule::class)->events());
    $commands = $events->filter(fn (Event $event) => $event->expression === '* * * * *' && $event->command !== null)->values();
    $polls = $commands->filter(fn (Event $event) => str_contains($event->command, 'feeds:poll'));

    expect($polls->map(fn (Event $event) => Str::afterLast($event->command, ' '))->all())->toBe(['dimria', 'lun', 'olx'])
        ->and($polls->every(fn (Event $event) => $event->runInBackground))->toBeTrue()
        ->and($commands)->toHaveCount(4)
        ->and($commands->every(fn (Event $event) => $event->withoutOverlapping))->toBeTrue()
        // cron waits for the worker, so nothing may come after it
        ->and($commands->last()->command)->toEndWith('queue:work --max-time=50')
        ->and($commands->last()->runInBackground)->toBeFalse()
        ->and($events->last())->toBe($commands->last());
});

it('goes on every minute with the searches that wait for a page', function () {
    $city = City::factory()->create();
    $waiting = Search::factory()->for($city)->create(['remaining' => 2]);
    Search::factory()->for($city)->create(['remaining' => 0]);
    Search::factory()->for($city)->create(['remaining' => 5, 'status' => SearchStatus::Paused]);

    collect(app(Schedule::class)->events())->sole(fn (Event $event) => $event->description === 'searches:show')->run(app());

    Queue::assertPushed(ShowResults::class, 1);
    Queue::assertPushed(ShowResults::class, fn (ShowResults $job) => $job->searchId === $waiting->id);
});
