<?php

use App\Contracts\CardSender;
use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Jobs\SendCard;
use App\Jobs\ShowResults;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Services\Listings\CitySnapshot;
use App\Services\Listings\StoreListing;
use App\Services\Sources\DimRia\DimRiaListingMapper;
use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\Lun\LunSource;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use Tests\Fakes\FakeCardSender;

beforeEach(function () {
    $this->freezeSecond();
    $this->city = City::factory()->create();
    $this->feed = $this->city->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12], 'interval_minutes' => 10]);
    $this->search = Search::factory()->for($this->city)->create(['started_at' => now()]);
    app()->instance(CardSender::class, $this->sender = new FakeCardSender);
    $this->card = ['realty_id' => 11, 'city_id' => 12, 'realty_type_id' => 2, 'advert_type_id' => 3, 'price' => 15000, 'currency_type' => 'грн', 'rooms_count' => 2, 'floor' => 3, 'total_square_meters' => 50, 'publishing_date' => '2026-10-03 12:00:00', 'actualized_at' => '2026-12-01 11:00:00'];
});

it('silently loads the baseline, serves it on request and sends only new arrivals later', function () {
    telegramAnswers();
    Http::fake([
        '*searchEngine*' => Http::sequence()->push(['items' => [11], 'count' => 1])->push(['items' => [12, 11], 'count' => 2]),
        '*data/11*' => Http::response($this->card),
        '*data/12*' => Http::response(['realty_id' => 12] + $this->card),
    ]);
    $this->artisan('feeds:poll')->assertSuccessful();
    $flat = Listing::sole();
    expect($flat->status)->toBe('active')->and($flat->actualized_at->hour)->toBe(9)
        ->and($this->sender->sent)->toBeEmpty();
    $this->search->refresh()->update(['remaining' => 5]);
    ShowResults::dispatch($this->search->id);
    expect($this->sender->sent)->toHaveCount(1);
    $this->travel(11)->minutes();
    $this->artisan('feeds:poll')->assertSuccessful();
    expect(Listing::count())->toBe(2)->and($this->sender->sent)->toHaveCount(2);
    MatchListing::dispatch($flat);
    expect($this->sender->sent)->toHaveCount(2);
});

it('rejects an inconsistent snapshot without affecting the city', function ($ids, $total) {
    Http::fake(['*' => Http::response(['count' => $total, 'items' => $ids])]);
    $listing = Listing::factory()->for($this->city)->create(['status' => 'active']);
    $this->artisan('feeds:poll')->assertFailed();
    expect($listing->refresh()->missing)->toBeFalse()->and($this->feed->refresh()->baseline_at)->toBeNull()
        ->and(Listing::count())->toBe(1);
})->with([[[11, 11], 2], [[11], 2], [[], 0], [[0], 1]]);

it('only withdraws a missing listing after a confirmed card and restores it on a live card', function () {
    Http::fake([
        '*searchEngine*' => Http::sequence()->push(['items' => [11], 'count' => 1])->push(['items' => [12], 'count' => 1])->push(['items' => [11, 12], 'count' => 2]),
        '*data/11*' => Http::sequence()->push($this->card)->push([])->push(['is_delete' => 69] + $this->card)->push($this->card),
        '*data/12*' => Http::response(['realty_id' => 12] + $this->card),
    ]);
    $this->artisan('feeds:poll');
    $flat = Listing::sole();
    $this->travel(10)->minutes();
    $this->artisan('feeds:poll');
    expect($flat->refresh()->status)->toBe('active')->and($flat->check_failures)->toBe(1)
        ->and($flat->next_check_at->eq(now()->addMinutes(5)))->toBeTrue();
    $this->travel(5)->minutes();
    $this->artisan('feeds:poll');
    expect($flat->refresh()->status)->toBe('inactive');
    $this->travel(5)->minutes();
    $this->artisan('feeds:poll');
    expect($flat->refresh()->status)->toBe('active')->and($flat->inactive_at)->toBeNull();
});

it('limits both runs together to twenty checks in a minute', function () {
    Queue::fake();
    Http::fake(function ($request) {
        if (str_contains($request->url(), 'searchEngine')) {
            return Http::response(['items' => range(1, 25), 'count' => 25]);
        }

        return Http::response(['realty_id' => (int) basename(parse_url($request->url(), PHP_URL_PATH))] + $this->card);
    });
    $this->artisan('feeds:poll');
    $this->artisan('feeds:poll');
    expect(Listing::where('status', 'active')->count())->toBe(20);
    $this->travel(1)->minute();
    $this->artisan('feeds:poll');
    expect(Listing::where('status', 'active')->count())->toBe(25);
    Queue::assertNotPushed(MatchListing::class);
});

it('queues a general match only for a first reading strictly newer than the baseline', function (int $offset, int $expected) {
    Queue::fake();
    $this->feed->forceFill(['baseline_at' => now()])->save();
    $flat = Listing::factory()->for($this->city)->create([
        'external_id' => '11',
        'status' => 'pending',
        'created_at' => now()->addSeconds($offset),
    ]);
    $this->travel(1)->minute();
    app(StoreListing::class)->checked($this->feed, $flat, (new DimRiaListingMapper)->map($this->card));

    expect($flat->refresh()->status)->toBe('active');
    Queue::assertPushed(MatchListing::class, $expected);
})->with([[-1, 0], [0, 0], [1, 1]]);

it('queues a general match when a baseline listing changes or returns later', function (bool $returns) {
    Queue::fake();
    $this->feed->forceFill(['baseline_at' => now()])->save();
    $flat = Listing::factory()->for($this->city)->create(['external_id' => '11', 'status' => 'pending']);
    $mapper = new DimRiaListingMapper;
    $raw = $mapper->map($this->card);
    $store = app(StoreListing::class);
    $store->checked($this->feed, $flat, $raw);
    Queue::assertNotPushed(MatchListing::class);

    $this->travel(1)->minute();
    if ($returns) {
        $store->checked($this->feed, $flat, null);
    } else {
        $raw = $mapper->map(['price' => 8000] + $this->card);
    }
    $store->checked($this->feed, $flat, $raw);

    expect($flat->refresh()->status)->toBe('active')->and($flat->last_changed_at->eq(now()))->toBeTrue();
    Queue::assertPushed(MatchListing::class, 1);
    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->searchId === null && $job->listing->is($flat));
})->with([false, true]);

it('does not take a new point of a flat for a change of the listing', function () {
    Queue::fake();
    $this->feed->forceFill(['baseline_at' => now()])->save();
    $flat = Listing::factory()->for($this->city)->create(['external_id' => '11', 'status' => 'pending']);
    $store = app(StoreListing::class);
    // Saved before the bot kept the points
    $store->checked($this->feed, $flat, (new DimRiaListingMapper)->map($this->card));
    $waiting = Decision::factory()->for($flat)->for($this->search)->create();

    foreach ([[46.4825, 30.7233], [46.4831, 30.7240]] as [$latitude, $longitude]) {
        $this->travel(1)->day();
        $store->checked($this->feed, $flat, (new DimRiaListingMapper)->map(['latitude' => $latitude, 'longitude' => $longitude] + $this->card));

        expect($flat->refresh()->only('latitude', 'longitude'))->toBe(['latitude' => $latitude, 'longitude' => $longitude])
            ->and($flat->last_changed_at)->toBeNull()
            ->and($waiting->fresh())->not->toBeNull();
    }
    Queue::assertNotPushed(MatchListing::class);
});

it('writes the districts of the neighbours at every reading and does not take them for a change', function () {
    Queue::fake();
    $this->feed->forceFill(['baseline_at' => now()])->save();
    $flat = Listing::factory()->for($this->city)->create(['external_id' => '11', 'status' => 'pending']);
    $store = app(StoreListing::class);
    $raw = (new DimRiaListingMapper)->map(['latitude' => 46.4825, 'longitude' => 30.7233] + $this->card);
    $store->checked($this->feed, $flat, $raw);
    expect($flat->refresh()->nearby_districts)->toBe(['districts' => [], 'boroughs' => []]);

    Listing::factory()->for($this->city)->create(['latitude' => 46.4835, 'longitude' => 30.7233, 'district' => 'Центр']);
    $this->travel(1)->day();
    $store->checked($this->feed, $flat, $raw);

    expect($flat->refresh()->nearby_districts['districts'])->toBe([['Центр']])->and($flat->last_changed_at)->toBeNull();
    Queue::assertNotPushed(MatchListing::class);
});

it('keeps an addressed match for a waiting card older than the baseline', function () {
    Queue::fake();
    $this->feed->forceFill(['baseline_at' => now()])->save();
    $flat = Listing::factory()->for($this->city)->create([
        'external_id' => '11',
        'status' => 'active',
        'created_at' => now()->subDay(),
        'last_checked_at' => now()->subMinute(),
    ]);
    Decision::factory()->for($flat)->for($this->search)->create();
    app(StoreListing::class)->checked($this->feed, $flat, (new DimRiaListingMapper)->map($this->card));

    expect($flat->refresh()->last_changed_at)->toBeNull()->and($flat->decisions()->count())->toBe(0);
    Queue::assertPushed(MatchListing::class, 1);
    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->listing->is($flat)
        && $job->searchId === $this->search->id && $job->started === $this->search->started_at->getTimestamp());
});

it('pauses after five broken cards', function () {
    Http::fake(['*searchEngine*' => Http::response(['items' => range(1, 9), 'count' => 9]), '*data/*' => Http::response([])]);
    $this->artisan('feeds:poll');
    expect($this->feed->refresh()->paused_until->eq(now()->addMinutes(15)))->toBeTrue();
    $this->travel(6)->minutes();
    $this->artisan('feeds:poll');
    Http::assertSentCount(6);
});

it('recognizes only explicit withdrawals', function () {
    Http::fake(['*data/*' => Http::sequence()->push(['realty_id' => 15] + $this->card)->push(['advert_type_id' => 1] + $this->card),
        '*flatfy*' => Http::sequence()->push(['error' => ['message' => 'Realty not found']], 400)->push([], 403)]);
    $site = app(DimRiaSource::class);
    expect(fn () => $site->check(11, 12, 5))->toThrow(RuntimeException::class);
    expect($site->check(11, 12, 5))->toBeNull();
    expect(app(LunSource::class)->check('12', 5))->toBeNull();
    expect(fn () => app(LunSource::class)->check('12', 5))->toThrow(RequestException::class);
});

it('does not need all the fields to see that a flat is gone', function (array $gone) {
    Http::fake(['*data/*' => Http::response($gone + ['price' => null, 'rooms_count' => null] + $this->card)]);

    expect(app(DimRiaSource::class)->check(11, 12, 5))->toBeNull();
})->with([
    'withdrawn' => [['is_delete' => 69]],
    'for sale now' => [['advert_type_id' => 1]],
    'not a flat' => [['realty_type_id' => 1]],
    'in another city' => [['city_id' => 10]],
]);

it('offers two pages to the requesting person only and rechecks stale cards', function () {
    telegramAnswers();
    $this->feed->forceFill(['baseline_at' => now()->subDay()])->save();
    $this->search->refresh()->update(['remaining' => 5]);
    Search::factory()->for($this->city)->create();
    Listing::factory(7)->for($this->city)->create(['status' => 'active', 'last_checked_at' => now()]);
    $old = Listing::factory()->for($this->city)->create(['status' => 'active', 'last_checked_at' => now()->subMinutes(12)]);
    Listing::factory()->for($this->city)->create(['status' => 'active', 'last_checked_at' => now()->subDays(3)]);
    ShowResults::dispatch($this->search->id);
    expect(Decision::count())->toBe(5)->and($this->sender->sent)->toHaveCount(4)
        ->and($old->refresh()->requested_at)->not->toBeNull();
    $this->search->refresh()->update(['remaining' => 5]);
    ShowResults::dispatch($this->search->id);
    expect(Decision::count())->toBe(8)->and($this->sender->sent)->toHaveCount(7);
});

it('locks a delivery and reloads the decision after acquiring the lock', function () {
    $decision = Decision::factory()->create();
    $lock = Cache::lock("delivery:{$decision->search_id}:{$decision->listing_id}", 90);
    $lock->get();
    $job = (new SendCard($decision))->withFakeQueueInteractions();
    $job->handle($this->sender);
    $job->assertReleased(30);
    $lock->release();
    Decision::whereKey($decision->id)->update(['sent_at' => now()]);
    $job->handle($this->sender);
    expect($this->sender->sent)->toBeEmpty();
});

it('rolls back a changed rent and a decision if their jobs cannot be saved', function () {
    $this->feed->forceFill(['baseline_at' => now()->subDay()])->save();
    $flat = Listing::factory()->for($this->city)->create(['external_id' => '11', 'last_checked_at' => now(), 'status' => 'active']);
    $this->travel(1)->minute();
    config(['queue.connections.broken' => ['table' => 'no_such_table'] + config('queue.connections.database'), 'queue.default' => 'broken']);
    expect(fn () => app(StoreListing::class)->checked($this->feed, $flat, (new DimRiaListingMapper)->map($this->card)))->toThrow(QueryException::class)
        ->and($flat->refresh()->price)->toBe(12000);
    $flat->update(['last_changed_at' => now()]);
    expect(fn () => app()->call([new MatchListing($flat), 'handle']))->toThrow(QueryException::class)
        ->and(Decision::count())->toBe(0);
});

it('returns an abandoned job to the database queue after its lease', function () {
    config(['queue.default' => 'database']);
    MatchListing::dispatch(Listing::factory()->create());
    $job = Queue::pop();
    expect(Queue::pop())->toBeNull();
    $this->travel(91)->seconds();
    expect(Queue::pop()->getJobId())->toEqual($job->getJobId());
});

it('ignores start in a group', function () {
    say('/start invite', chat: ChatType::GROUP)->assertNoReply();
});

it('keeps the first LUN sweep quiet and finds a new listing below the old mark', function () {
    $this->feed->update(['enabled' => false]);
    $this->city->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 10016589]]);
    $visit = 0;
    Http::fake(function ($request) use (&$visit) {
        $page = $request['page'];
        if ($page === 1) {
            $visit++;
        }
        $ids = match ($page) {
            1 => range(1, 24),
            2 => $visit < 3 ? [25] : [25, 26],
            default => [],
        };

        return Http::response(['data' => array_map(fn ($id) => ['id' => $id, 'section_id' => 2, 'price' => 11000, 'currency' => 'UAH'], $ids)]);
    });
    $this->artisan('feeds:poll')->assertSuccessful();
    expect(Listing::count())->toBe(25)->and(Decision::count())->toBe(0);
    $this->travel(6)->minutes();
    $this->artisan('feeds:poll')->assertSuccessful();
    $this->travel(6)->minutes();
    $this->artisan('feeds:poll')->assertSuccessful();
    expect(Decision::sole()->listing->external_id)->toBe('26');
});

it('validates a large city against the total of the disjoint room groups', function () {
    // As in Kyiv, but there are more than 10,000 with two rooms or more
    $flats = [...array_fill(0, 5300, 1), ...array_fill(0, 5200, 2), ...array_fill(0, 4000, 3), ...array_fill(0, 1000, 4)];
    Http::fake(function ($request) use ($flats) {
        $rooms = $request['characteristic'][209] ?? [];
        $found = array_keys(array_filter($flats, fn (int $has) => $has >= ($rooms['from'] ?? 0) && $has <= ($rooms['to'] ?? 99)));

        return Http::response(['count' => count($found), 'items' => array_map(fn (int $flat) => $flat + 1, array_slice($found, 1000 * $request['page'], 1000))]);
    });

    $result = app(CitySnapshot::class)->poll($this->feed, now()->addSeconds(30));

    expect($result->new)->toBe(15500)->and(Listing::count())->toBe(15500);
});

it('does not offer a copy already delivered from another site', function () {
    telegramAnswers();
    $this->feed->forceFill(['baseline_at' => now()->subDay()])->save();
    $this->search->update(['remaining' => 5]);
    $first = Listing::factory()->for($this->city)->create(['source' => SourceName::Lun, 'original_key' => 'dimria:99']);
    Decision::factory()->for($first)->for($this->search)->create(['sent_at' => now()]);
    Listing::factory()->for($this->city)->create(['original_key' => 'dimria:99', 'status' => 'active', 'last_checked_at' => now()]);
    ShowResults::dispatch($this->search->id);
    expect($this->sender->sent)->toBeEmpty();
});

it('does not resend a price change and forgets answers when the text changes', function () {
    $this->feed->forceFill(['baseline_at' => now()->subDay()])->save();
    $flat = Listing::factory()->for($this->city)->create(['external_id' => '11', 'last_checked_at' => now(), 'status' => 'active']);
    ListingAnswer::factory()->create(['listing_id' => $flat->id]);
    $this->travel(1)->minute();
    $store = app(StoreListing::class);
    $store->checked($this->feed, $flat, (new DimRiaListingMapper)->map(['description' => 'Kitchen'] + $this->card));
    expect($flat->answers()->count())->toBe(0)->and($this->sender->sent)->toHaveCount(1);
    $this->travel(1)->minute();
    $store->checked($this->feed, $flat, (new DimRiaListingMapper)->map(['price' => 8000] + $this->card));
    expect($flat->refresh()->price)->toBe(8000)->and($this->sender->sent)->toHaveCount(1);
});
