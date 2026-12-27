<?php

use App\Enums\PollOutcome;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Feed;
use App\Models\Listing;
use App\Services\Listings\PollFeed;
use App\Services\Listings\PollResult;
use App\Services\Sources\DimRia\DimRiaSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeListingSource;

/**
 * The DIM.RIA feed of a city reads the given fake site instead.
 */
function feedOf(FakeListingSource $site, array $params = []): Feed
{
    app()->instance(DimRiaSource::class, $site);

    return City::factory()->create()->feeds()->create(['source' => SourceName::DimRia, 'params' => $params]);
}

/**
 * The site has changed: the same feed now reads another fake site.
 */
function siteNow(FakeListingSource $site): FakeListingSource
{
    app()->instance(DimRiaSource::class, $site);

    return $site;
}

function pollFeed(Feed $feed, int $seconds = 40): PollResult
{
    return app(PollFeed::class)->poll($feed->refresh(), now()->addSeconds($seconds));
}

beforeEach(function () {
    $this->freezeSecond();
});

it('reads up to 40 listings on the first poll and remembers the top five', function () {
    $site = FakeListingSource::newestFrom(100);
    $feed = feedOf($site);

    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::FirstPoll)
        ->and([$result->read, $result->new])->toBe([40, 40])
        ->and($site->served)->toBe(40)
        ->and($feed->refresh()->read_until_ids)->toBe(['100', '99', '98', '97', '96'])
        ->and(Listing::count())->toBe(40);
});

it('reads down to the mark and ten more, then moves the mark', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    $site = siteNow(FakeListingSource::newestFrom(103));
    $result = pollFeed($feed);

    // 103-101 are new, 100 is the mark, 99-90 are read in case a late listing sits just below it
    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and([$result->read, $result->new])->toBe([14, 3])
        ->and($site->served)->toBe(14)
        // the saved ones are known by their ids, the site is asked only for the new ones
        ->and($site->cards)->toBe(3)
        ->and($feed->refresh()->read_until_ids)->toBe(['103', '102', '101', '100', '99']);
});

it('reads whole LUN cards without checking whether their IDs are already saved', function () {
    Queue::fake();
    $feed = City::factory()->create()->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 10016589]]);
    $item = fn (int $id, int $price = 12000) => ['id' => $id, 'section_id' => 2, 'price' => $price, 'currency' => 'UAH'];
    $items = [$item(2), $item(1)];
    Http::fake(function ($request) use (&$items) {
        return Http::response(['data' => $request['page'] === 1 ? $items : []]);
    });

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        // Less than nine seconds keeps the extra sweep out of these ordinary polls.
        $first = pollFeed($feed, seconds: 8);
        expect([$first->read, $first->new])->toBe([2, 2])
            ->and($feed->refresh()->read_until_ids)->toBe(['2', '1']);

        $this->travel(1)->minute();
        $items = [$item(3), $item(2, 9000), $item(1)];
        $second = pollFeed($feed, seconds: 8);
        expect([$second->read, $second->new])->toBe([3, 1])
            ->and($second->outcome)->toBe(PollOutcome::Complete)
            ->and($feed->refresh()->read_until_ids)->toBe(['3', '2', '1'])
            ->and(Listing::count())->toBe(3)
            ->and(Listing::firstWhere('external_id', '2')->price)->toBe(9000);

        $lookups = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'select exists(')
            && str_contains($query['query'], 'from `listings` where `source`')
            && str_contains($query['query'], '`external_id`'));
        expect($lookups)->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('finds the mark when its top listing was removed', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    siteNow(new FakeListingSource([101, ...range(99, 1)]));
    $result = pollFeed($feed);

    // 101 is new, 99 is the mark now, then ten more
    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and([$result->read, $result->new])->toBe([12, 1]);
});

it('keeps the mark when time runs out, so the next poll reads what was missed', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    siteNow(FakeListingSource::newestFrom(110, secondsEach: 10));
    $cut = pollFeed($feed, seconds: 25);

    expect($cut->outcome)->toBe(PollOutcome::OutOfTime)
        ->and([$cut->read, $cut->new])->toBe([3, 3])
        ->and($feed->refresh()->read_until_ids)->toBe(['100', '99', '98', '97', '96']);

    $site = siteNow(FakeListingSource::newestFrom(110));
    $next = pollFeed($feed);

    expect($next->outcome)->toBe(PollOutcome::Complete)
        ->and($next->new)->toBe(7)
        // no time goes to the three already saved: otherwise a long list would never be finished
        ->and($site->cards)->toBe(7)
        ->and(Listing::whereBetween('external_id', ['101', '110'])->count())->toBe(10)
        ->and($feed->refresh()->read_until_ids)->toBe(['110', '109', '108', '107', '106']);
});

it('reads every new listing when many are published at once', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    // one account published 64 flats within seconds
    siteNow(FakeListingSource::newestFrom(164));
    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and($result->new)->toBe(64)
        ->and($feed->refresh()->read_until_ids)->toBe(['164', '163', '162', '161', '160']);
});

it('moves the mark at 200 listings and warns that some may be missed', function () {
    Log::spy();
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    siteNow(FakeListingSource::newestFrom(350));
    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::PossibleGap)
        ->and($result->read)->toBe(200)
        ->and($feed->refresh()->read_until_ids)->toBe(['350', '349', '348', '347', '346']);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'possible gap'))->once();
});

it('is complete when the list ends before the mark', function () {
    $feed = feedOf(new FakeListingSource([3, 2, 1]));

    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and($feed->refresh()->read_until_ids)->toBe(['3', '2', '1']);
});

it('keeps the mark of an empty list', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    siteNow(new FakeListingSource([]));
    pollFeed($feed);

    expect($feed->refresh()->read_until_ids)->toBe(['100', '99', '98', '97', '96']);
});

it('records the poll and plans the next one', function () {
    $feed = feedOf(new FakeListingSource([1]));

    pollFeed($feed);

    $feed->refresh();
    expect($feed->last_success_at->equalTo(now()))->toBeTrue()
        ->and($feed->next_poll_at->equalTo(now()->addMinutes(5)))->toBeTrue()
        ->and($feed->failures)->toBe(0);
});

it('records a site failure, keeps what was read before it and the mark', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);
    $feed->update(['params' => ['fail_at' => 2]]);
    siteNow(FakeListingSource::newestFrom(110));

    $first = pollFeed($feed);
    $second = pollFeed($feed);

    $feed->refresh();
    expect($first->outcome)->toBe(PollOutcome::Failed)
        ->and($first->new)->toBe(2)
        ->and($second->new)->toBe(0)
        ->and($feed->failures)->toBe(2)
        ->and($feed->last_error)->toBe('ConnectionException: cURL error 28: Operation timed out')
        ->and($feed->read_until_ids)->toBe(['100', '99', '98', '97', '96'])
        // after a failure the site is asked again on the usual interval, not every minute
        ->and($feed->next_poll_at->equalTo(now()->addMinutes(5)))->toBeTrue();
});

it('clears the failures once a poll works again', function () {
    $feed = feedOf(FakeListingSource::newestFrom(10), ['fail_at' => 0]);
    pollFeed($feed);
    $feed->update(['params' => []]);

    pollFeed($feed);

    expect($feed->refresh()->failures)->toBe(0);
});

it('records a broken feed instead of failing', function () {
    app()->forgetInstance(DimRiaSource::class);
    $feed = City::factory()->create()->feeds()->create(['source' => SourceName::DimRia, 'params' => []]);

    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::Failed)
        ->and($feed->refresh()->last_error)->toBe('InvalidArgumentException: DIM.RIA needs state_id and city_id as numbers.');
});

it('skips a listing the database cannot hold and reads on', function () {
    Log::spy();
    $feed = feedOf(FakeListingSource::newestFrom(10), ['too_long_at' => 3]);

    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and([$result->read, $result->new])->toBe([10, 9])
        ->and(Listing::where('external_id', '7')->exists())->toBeFalse()
        ->and($feed->refresh()->failures)->toBe(0);

    // the listing is not lost silently: the log names it
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'https://example.test/7'))->once();
});

it('records an error of any length', function () {
    $feed = feedOf(FakeListingSource::newestFrom(10), ['fail_at' => 0, 'error' => str_repeat('я', 3000)]);

    $result = pollFeed($feed);

    expect($result->outcome)->toBe(PollOutcome::Failed)
        ->and($feed->refresh()->failures)->toBe(1)
        ->and($feed->last_error)->toStartWith('ConnectionException: яяя');
});

it('is not fooled by a listing of the mark raised back to the top', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    // 98 is in the mark, but its owner raised it above eight new listings
    siteNow(new FakeListingSource([98, ...range(108, 99), ...range(97, 1)]));
    $result = pollFeed($feed);

    // 98, eight new, then ten saved in a row: 100, 99, 97-90
    expect($result->outcome)->toBe(PollOutcome::Complete)
        ->and([$result->read, $result->new])->toBe([19, 8]);
});

it('warns of a gap when listings are still new at the limit, even after the mark', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    siteNow(new FakeListingSource([98, ...range(350, 99), ...range(97, 1)]));

    expect(pollFeed($feed)->outcome)->toBe(PollOutcome::PossibleGap);
});

it('picks up a listing that was skipped as unfinished, once it is ready', function () {
    $feed = feedOf(FakeListingSource::newestFrom(100));
    pollFeed($feed);

    // the owner of 101 is still filling it in; eight more came after it
    siteNow(FakeListingSource::newestFrom(109));
    $feed->update(['params' => ['unfinished' => [101]]]);
    pollFeed($feed);
    expect(Listing::where('external_id', '101')->exists())->toBeFalse();

    $feed->update(['params' => []]);
    $result = pollFeed($feed);

    expect($result->new)->toBe(1)
        ->and(Listing::where('external_id', '101')->exists())->toBeTrue();
});
