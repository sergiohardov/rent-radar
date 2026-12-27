<?php

use App\Contracts\CardSender;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Enums\SearchStatus;
use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Listings\StoreListing;
use App\Services\Sources\RawListing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardSender;

/**
 * Reads a two-room flat for 12 000 hryvnias from a site, as a poll does.
 */
function readFlat(City $city, string $id = '1', ?int $floor = 5, int $rooms = 2, ?string $description = null): bool
{
    return app(StoreListing::class)->store(new RawListing(
        source: SourceName::DimRia,
        externalId: $id,
        url: "https://example.test/{$id}",
        raw: [],
        description: $description,
        price: 12000,
        currency: Currency::Uah,
        rooms: $rooms,
        floor: $floor,
    ), $city);
}

beforeEach(function () {
    app()->instance(CardSender::class, $this->sender = new FakeCardSender);
    $this->city = City::factory()->create();
});

it('keeps a decision for every active search the listing suits', function () {
    $suits = Search::factory()->for($this->city)->create(['rooms_min' => 2]);
    $suitsToo = Search::factory()->for($this->city)->create(['price_max' => 15000]);
    Search::factory()->for($this->city)->create(['rooms_min' => 3]);
    Search::factory()->for($this->city)->create(['status' => SearchStatus::Paused]);
    Search::factory()->create();

    // the test queue runs a job at once
    readFlat($this->city);

    expect(Decision::pluck('search_id')->all())->toBe([$suits->id, $suitsToo->id])
        ->and(Decision::first()->listing->is(Listing::sole()))->toBeTrue()
        ->and(Decision::first()->unknown->all())->toBe([]);
});

it('sends one card for a flat listed on two sites', function () {
    Search::factory()->for($this->city)->create();
    $original = new RawListing(SourceName::Olx, '944852868', 'https://www.olx.ua/x-ID11Vwoo.html', []);
    $copy = new RawListing(SourceName::Lun, '4731869252', 'https://www.olx.ua/x-ID11Vwoo.html', [], originalKey: 'olx:944852868');

    foreach ([$original, $copy] as $listing) {
        app(StoreListing::class)->store($listing, $this->city);
    }

    expect(Listing::pluck('original_key')->all())->toBe(['olx:944852868', 'olx:944852868'])
        ->and(Decision::sole()->listing->source)->toBe(SourceName::Olx)
        ->and($this->sender->sent)->toHaveCount(1);
});

it('takes the copy when the original does not suit by its fields', function () {
    // the owner has mistaken on one of the sites
    Search::factory()->for($this->city)->create(['rooms_min' => 2]);
    $listing = fn (SourceName $source, int $rooms) => new RawListing($source, '1', 'https://www.olx.ua/x-ID1.html', [], rooms: $rooms, originalKey: 'olx:1');

    app(StoreListing::class)->store($listing(SourceName::Olx, 1), $this->city);
    app(StoreListing::class)->store($listing(SourceName::Lun, 2), $this->city);

    expect(Decision::sole()->listing->source)->toBe(SourceName::Lun);
});

it('does not look for those who cannot get a card', function (string $close) {
    Search::factory()->for($this->city)->create()->user->{$close}();

    readFlat($this->city);

    expect(Decision::count())->toBe(0);
})->with([
    'an admin closed the access' => 'block',
    'the person blocked the bot' => 'markBotBlocked',
]);

it('sends a card for every decision', function () {
    Search::factory(2)->for($this->city)->create();

    readFlat($this->city);

    expect($this->sender->sent)->toBe(Decision::pluck('id')->all())
        ->and($this->sender->sent)->toHaveCount(2);
});

it('remembers what is unknown about the listing', function () {
    Search::factory()->for($this->city)->create(['floor_max' => 10, 'area_min' => 40, 'rooms_min' => 2]);

    readFlat($this->city, floor: null);

    expect(Decision::sole()->unknown->all())->toBe([Condition::Floor, Condition::Area]);
});

it('remembers that the flat is a euro two-room one', function () {
    Search::factory()->for($this->city)->create(['rooms_min' => 2]);

    readFlat($this->city, 'euro', rooms: 1, description: 'Здам євродвушку');
    readFlat($this->city, 'plain');

    expect(Decision::pluck('euro_two_room')->all())->toBe([true, false]);
});

it('does not repeat decisions and cards when the job runs again', function () {
    Search::factory()->for($this->city)->create();
    readFlat($this->city);

    MatchListing::dispatch(Listing::sole());

    expect(Decision::count())->toBe(1)
        ->and($this->sender->sent)->toHaveCount(1);
});

it('queues one job per new listing and none for a listing read again', function () {
    Queue::fake();

    readFlat($this->city, '1');
    readFlat($this->city, '2');
    readFlat($this->city, '1');

    Queue::assertPushed(MatchListing::class, 2);
});

it('saves the listing and its job in one transaction', function () {
    config(['queue.default' => 'database']);
    readFlat($this->city, 'with a job');
    expect(DB::table('jobs')->count())->toBe(1);

    // the job cannot be saved, so the listing must not be either: the next poll takes it as new
    config(['queue.connections.broken' => ['table' => 'no_such_table'] + config('queue.connections.database')]);
    config(['queue.default' => 'broken']);

    expect(fn () => readFlat($this->city, 'without a job'))->toThrow(QueryException::class)
        ->and(Listing::pluck('external_id')->all())->toBe(['with a job']);
});
