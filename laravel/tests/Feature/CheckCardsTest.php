<?php

use App\Enums\SourceName;
use App\Filament\Resources\Feeds\FeedResource;
use App\Filament\Resources\Feeds\Pages\ListFeeds;
use App\Jobs\MatchListing;
use App\Mail\HealthMail;
use App\Models\Admin;
use App\Models\City;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Search;
use App\Models\Settings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

// The bot reads the cards of a city again and again: 20 a minute on each site for all the cities together

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    $this->city = City::factory()->create();
    $this->feed = $this->city->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12], 'interval_minutes' => 10]);
    Search::factory()->for($this->city)->create(['started_at' => now()]);

    // The site: what is in its list, and what is special about a card. A number is the code of a refusal
    $this->list = [];
    $this->cards = [];
    $this->read = [];
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'searchEngine')) {
            if (is_int($this->list)) {
                return Http::response('', $this->list);
            }

            return Http::response(['items' => $this->list, 'count' => count($this->list)]);
        }
        $this->read[] = $id = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));
        if (str_contains($request->url(), 'flatfy')) {
            return Http::response(['data' => ['id' => $id, 'section_id' => 2, 'price' => 11000, 'currency' => 'UAH']]);
        }
        if (is_int($this->cards[$id] ?? null)) {
            return Http::response('', $this->cards[$id]);
        }

        return Http::response(($this->cards[$id] ?? []) + [
            'realty_id' => $id, 'city_id' => 12, 'realty_type_id' => 2, 'advert_type_id' => 3,
            'price' => 15000, 'currency_type' => 'грн', 'rooms_count' => 2, 'floor' => 3, 'total_square_meters' => 50,
            'publishing_date' => '2026-10-03 12:00:00',
        ]);
    });

    // A card read long ago, its time has come
    $this->overdue = fn (int $id, ?City $city = null) => Listing::factory()->for($city ?? $this->city)->create([
        'external_id' => (string) $id, 'status' => 'active', 'last_checked_at' => now()->subDays(3), 'next_check_at' => now()->subDays(2),
    ]);
    $this->poll = function (int $minutes = 1) {
        foreach (range(1, $minutes) as $minute) {
            $this->artisan('feeds:poll');
            $this->travel(1)->minutes();
        }
    };
});

it('does not spend its reads on a city nobody searches in', function () {
    $idle = City::factory()->create();
    $idle->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 10, 'state_id' => 10]]);
    foreach (range(1001, 1030) as $id) {
        ($this->overdue)($id, $idle);
    }
    $this->travel(1)->minutes();
    ($this->overdue)(11);
    $this->list = [11];

    ($this->poll)();

    expect($this->read)->toBe([11]);
});

it('reads the cards of all the cities in turn', function (?string $status) {
    // The other city has come later, and it is much larger
    ($this->overdue)(11)->update(['status' => $status]);
    ($this->overdue)(12)->update(['status' => $status]);
    $this->travel(1)->minutes();
    $large = City::factory()->create();
    $large->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12]]);
    Search::factory()->for($large)->create();
    foreach (range(1001, 1040) as $id) {
        ($this->overdue)($id, $large)->update(['status' => $status]);
    }
    Feed::query()->update(['baseline_at' => now(), 'next_poll_at' => now()->addHour()]);

    ($this->poll)();

    expect($this->read)->toHaveCount(20)->toContain(11, 12);
})->with(['new' => 'pending', 'read before' => 'active']);

it('reads the newest of a city first, whatever group of rooms the site gives it in', function () {
    $this->list = [31, 33, 35, 32, 34, 36];

    ($this->poll)();

    expect($this->read)->toBe([36, 35, 34, 33, 32, 31]);
});

it('reads new listings before those gone from the list during a break', function () {
    foreach (range(1, 40) as $id) {
        ($this->overdue)($id);
    }
    // half of them are still there, so the regular checks have work as well
    $this->list = [101, ...range(1, 20)];

    ($this->poll)();

    expect($this->read)->toContain(101);
});

it('waits for a listing its owner is still filling in, and tells every search about it then', function () {
    $this->list = [11];
    // the list is read every ten minutes
    ($this->poll)(10);
    $this->list = [11, 12, 13, 14, 15, 16];
    $this->cards = array_fill_keys(range(12, 16), [
        'is_not_ready_to_publish' => 1, 'price' => 0, 'currency_type' => null, 'rooms_count' => null, 'total_square_meters' => null,
    ]);
    ($this->poll)();
    // five of them in a row are not a failure of the site
    expect($this->feed->refresh())->paused_until->toBeNull()->card_failures->toBe(0)
        ->and(Listing::where('status', 'inactive')->count())->toBe(5);

    // one search more, later than the listing was found
    Search::factory()->for($this->city)->create(['started_at' => now()]);
    unset($this->cards[12]);
    ($this->poll)(10);

    $flat = Listing::firstWhere('external_id', '12');
    expect($flat->status)->toBe('active')
        ->and($flat->last_changed_at->gt(Search::max('started_at')))->toBeTrue();
    Queue::assertPushed(MatchListing::class, fn (MatchListing $job) => $job->listing->is($flat) && $job->searchId === null);
});

it('gives a site all its tries again after a pause', function () {
    $this->list = range(1, 9);
    $this->cards = array_fill_keys($this->list, ['realty_id' => 0]);
    ($this->poll)();
    expect($this->feed->refresh()->paused_until)->not->toBeNull()->and($this->read)->toHaveCount(5);

    $this->travel(15)->minutes();
    ($this->poll)();

    expect($this->read)->toHaveCount(10);
});

describe('a site that refuses', function () {
    beforeEach(function () {
        $this->other = City::factory()->create();
        $this->otherFeed = $this->other->feeds()->create(['source' => SourceName::DimRia, 'params' => ['city_id' => 12, 'state_id' => 12]]);
        Search::factory()->for($this->other)->create();
        foreach (range(1, 9) as $id) {
            ($this->overdue)($id);
            ($this->overdue)(100 + $id, $this->other);
        }
        Feed::query()->update(['baseline_at' => now(), 'next_poll_at' => now()->addHour()]);
    });

    it('is left alone in all the cities after five failures together', function () {
        $this->cards = array_fill_keys([...range(1, 9), ...range(101, 109)], 429);

        ($this->poll)(3);

        expect($this->read)->toHaveCount(5)
            ->and($this->feed->refresh()->paused_until)->not->toBeNull()
            ->and($this->otherFeed->refresh()->paused_until)->not->toBeNull();
    });

    it('is not left alone while the cards of one city are read', function () {
        $this->cards = array_fill_keys(range(1, 9), 429);

        ($this->poll)();

        expect($this->read)->toHaveCount(18)
            ->and($this->otherFeed->refresh()->paused_until)->toBeNull();
    });

    it('does not stop the other sites', function () {
        $this->cards = array_fill_keys([...range(1, 9), ...range(101, 109)], 429);
        $lun = $this->city->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 1]]);
        $lun->forceFill(['baseline_at' => now(), 'next_poll_at' => now()->addHour()])->save();
        ($this->overdue)(501)->update(['source' => SourceName::Lun]);

        ($this->poll)();

        expect($this->read)->toContain(501)
            ->and($lun->refresh()->paused_until)->toBeNull();
    });
});

it('has twenty reads a minute on each site', function () {
    $lun = $this->city->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 1]]);
    foreach (range(1, 25) as $id) {
        ($this->overdue)($id);
        ($this->overdue)(500 + $id)->update(['source' => SourceName::Lun]);
    }
    Feed::query()->update(['baseline_at' => now(), 'next_poll_at' => now()->addHour()]);

    ($this->poll)();

    expect(array_filter($this->read, fn (int $id) => $id < 500))->toHaveCount(20)
        ->and(array_filter($this->read, fn (int $id) => $id > 500))->toHaveCount(20);
});

it('says why the cards are not read', function () {
    Exceptions::fake();
    $this->list = range(1, 5);
    $this->cards = array_fill_keys($this->list, ['realty_id' => 0]);

    ($this->poll)();

    Exceptions::assertReportedCount(5);
    $this->actingAs(Admin::factory()->create());
    Livewire::test(ListFeeds::class)->assertSee('RuntimeException: Missing or unexpected DIM.RIA card id');
    expect(FeedResource::getNavigationBadge())->toBe('1');
});

describe('a card without a field the searches decide by', function () {
    beforeEach(function () {
        Mail::fake();
        Settings::current()->fill(['technical_email' => 'tech@example.com'])->save();
        $this->list = range(1, 9);
        ($this->poll)();
        // the next reading of the same cards
        $this->travel(24)->hours();
        $this->read = [];
    });

    it('is a failure of the site and not news about the flat', function (array $changed, string $field) {
        $this->cards = array_fill_keys($this->list, $changed);

        ($this->poll)();
        $this->artisan('health:check');

        expect($this->read)->toHaveCount(5)
            ->and($this->feed->refresh()->paused_until)->not->toBeNull()
            ->and(Listing::where(['status' => 'active', 'price' => 15000, 'currency' => 'UAH', 'rooms' => 2, 'floor' => 3, 'area' => 50])->count())->toBe(9)
            ->and(implode("\n", Mail::queued(HealthMail::class)->sole()->troubles))->toContain("DIM.RIA card without {$field}");
        Queue::assertNotPushed(MatchListing::class);
    })->with([
        'no price' => [['price' => null], 'price'],
        'the price in words' => [['price' => 'договірна'], 'price'],
        // what the site keeps until the owner has set one
        'a zero for the price' => [['price' => 0], 'price'],
        'no currency' => [['currency_type' => null], 'currency'],
        'a currency the bot does not know' => [['currency_type' => 'zł'], 'currency'],
        'no rooms' => [['rooms_count' => null], 'rooms'],
        'no floor' => [['floor' => null], 'floor'],
        'no area' => [['total_square_meters' => null], 'area'],
        'several at once' => [['price' => null, 'floor' => null], 'price, floor'],
    ]);

    it('keeps what is known until it can be read, and the others are read meanwhile', function () {
        $this->cards = array_fill_keys([2, 4, 6, 8], ['price' => null]);

        ($this->poll)();

        $flat = Listing::firstWhere('external_id', '2');
        expect($this->read)->toHaveCount(9)
            ->and($this->feed->refresh()->paused_until)->toBeNull()
            ->and($flat)->price->toBe(15000)->check_failures->toBe(1);

        $this->cards = [2 => ['price' => 14000]];
        ($this->poll)(5);
        expect($flat->refresh())->price->toBe(14000)->check_failures->toBe(0);
        Queue::assertPushed(MatchListing::class, 1);
    });

    it('may have the ground floor', function () {
        $this->cards = array_fill_keys($this->list, ['floor' => 0]);

        ($this->poll)();

        expect(Listing::where('floor', 0)->count())->toBe(9);
    });
});

it('gives up a listing that is neither in the list nor by its link', function () {
    ($this->overdue)(11);
    ($this->overdue)(12);
    $this->list = [12, 13];
    $this->cards = [11 => 404, 12 => 404];

    foreach (range(1, 20) as $hour) {
        ($this->poll)();
        $this->travel(59)->minutes();
    }

    // the one still in the list may be hidden by an error of the site
    expect(Listing::firstWhere('external_id', '11')->status)->toBe('inactive')
        ->and(Listing::firstWhere('external_id', '12')->status)->toBe('active');
});

it('asks a site that refuses on the usual interval', function (int|array $list, int $minutes) {
    Exceptions::fake();
    $this->list = $list;

    $this->artisan('feeds:poll');

    expect($this->feed->refresh())->failures->toBe(1)
        ->and($this->feed->next_poll_at->eq(now()->addMinutes($minutes)))->toBeTrue();
})->with([
    'refused' => [403, 10],
    'the list has changed while it was read' => [[11, 11], 1],
]);
