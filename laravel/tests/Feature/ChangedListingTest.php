<?php

use App\Contracts\CardSender;
use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\DecisionStatus;
use App\Enums\SourceName;
use App\Jobs\MatchListing;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Services\Listings\PollFeed;
use App\Services\Listings\StoreListing;
use App\Services\Sources\RawListing;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardSender;

// The owner raises a listing and it comes again, perhaps with another price or text

beforeEach(function () {
    app()->instance(CardSender::class, $this->sender = new FakeCardSender);
    $this->search = Search::factory()->create(['price_max' => 15000]);
    $this->raw = fn (int $price = 16000, string $text = 'Здам квартиру', string $time = '2026-12-26 10:00') => new RawListing(
        SourceName::Olx, '1', 'https://www.olx.ua/x-ID1.html', ['price' => $price],
        description: $text, price: $price, currency: Currency::Uah, rooms: 2, area: 42.9,
        publishedAt: Carbon::parse($time)->toImmutable(), details: ['Без комісії'],
    );
    app(StoreListing::class)->store(($this->raw)(), $this->search->city);
    $this->listing = Listing::sole();
});

it('sends the card once the price goes down to the budget', function () {
    expect($this->sender->sent)->toBe([]);

    app(StoreListing::class)->update(($this->raw)(price: 14000));

    expect($this->listing->refresh()->only('price', 'raw'))->toBe(['price' => 14000, 'raw' => ['price' => 14000]])
        ->and($this->sender->sent)->toHaveCount(1);
});

it('does not send a second card', function () {
    app(StoreListing::class)->update(($this->raw)(price: 14000));
    app(StoreListing::class)->update(($this->raw)(price: 13000));

    expect($this->sender->sent)->toHaveCount(1)
        ->and(Decision::count())->toBe(1);
});

it('leaves a raised listing as it is when nothing has changed', function () {
    Queue::fake();

    app(StoreListing::class)->update(($this->raw)(time: '2026-12-27 10:00'));

    Queue::assertNothingPushed();
    // but the flat is still free
    expect($this->listing->refresh()->published_at->toDateString())->toBe('2026-12-27');
});

it('asks the model again only when the text has changed', function (array $change, int $answers, ?array $places) {
    Queue::fake();
    $this->listing->update(['text_places' => [['kind' => 'street', 'name' => 'Канатна']]]);
    ListingAnswer::create(['listing_id' => $this->listing->id, 'criterion_id' => Criterion::factory()->create()->id, 'answer' => Answer::No, 'quote' => 'ні']);

    app(StoreListing::class)->update(($this->raw)(...$change));

    Queue::assertPushed(MatchListing::class, 1);
    expect(ListingAnswer::count())->toBe($answers)
        ->and($this->listing->refresh()->text_places)->toBe($places);
})->with([
    'the price' => [['price' => 14000], 1, [['kind' => 'street', 'name' => 'Канатна']]],
    'the text' => [['text' => 'Можна з котом'], 0, null],
]);

it('decides again on a flat that was rejected', function () {
    Queue::fake();
    Decision::factory()->for($this->search)->for($this->listing)->create(['status' => DecisionStatus::Rejected, 'reason' => 'Можна з котом']);

    app(StoreListing::class)->update(($this->raw)(price: 14000, text: 'Можна з котом'));

    expect(Decision::count())->toBe(0);
    Queue::assertPushed(MatchListing::class);
});

it('notices the change in a poll when the site gives a listing whole', function () {
    $feed = $this->search->city->feeds()->create(['source' => SourceName::Olx, 'params' => ['region_id' => 9, 'city_id' => 62]]);
    fakeOlx();
    $poll = fn () => app(PollFeed::class)->poll($feed->fresh(), now()->addMinute());
    $poll();
    $page = json_decode(file_get_contents(__DIR__.'/../Fixtures/olx/offers-odesa.json'), true);
    data_set($page, 'data.1.params.0.value.value', 300);
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($page)]);

    $result = $poll();

    expect($result->new)->toBe(0)
        ->and(Listing::firstWhere('external_id', '944852868')->price)->toBe(300);
});
