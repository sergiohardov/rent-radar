<?php

use App\Enums\Answer;
use App\Enums\DecisionStatus;
use App\Enums\FeedbackReason;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\ModelCall;

it('deletes the answer of a site after a month and the listing after three', function () {
    $listing = fn (int $days) => Listing::factory()->create(['raw' => ['a' => 1], 'created_at' => now()->subDays($days), 'published_at' => now()->subDays($days)]);
    [$new, $month, $old] = [$listing(29), $listing(31), $listing(91)];
    $decision = Decision::factory()->for($old)->create();
    ListingAnswer::create(['listing_id' => $old->id, 'criterion_id' => Criterion::factory()->create()->id, 'answer' => Answer::Yes, 'quote' => 'так']);
    ModelCall::factory()->create(['listing_id' => $old->id, 'cost' => 300]);

    $this->artisan('listings:prune')->expectsOutput('Old listings deleted: 1, answers of the sites: 2')->assertSuccessful();

    expect(Listing::pluck('raw', 'id')->all())->toBe([$new->id => ['a' => 1], $month->id => []])
        ->and(Decision::whereKey($decision->id)->exists())->toBeFalse()
        ->and(ListingAnswer::count())->toBe(0)
        // the cost is counted by it
        ->and(ModelCall::sole()->only('listing_id', 'cost'))->toBe(['listing_id' => null, 'cost' => 300]);

    // the search itself is not touched
    expect($decision->search->fresh())->not->toBeNull();
});

it('keeps an old listing that is still needed', function (Closure $need) {
    $listing = Listing::factory()->create(['created_at' => now()->subDays(100), 'published_at' => now()->subDays(100)]);
    $need->call($this, $listing);

    $this->artisan('listings:prune')->expectsOutputToContain('Old listings deleted: 0');

    expect($listing->fresh())->not->toBeNull();
})->with([
    'its owner has raised it' => [fn (Listing $listing) => $listing->update(['published_at' => now()->subDay()])],
    'a complaint is about it' => [fn (Listing $listing) => Feedback::give(Decision::factory()->for($listing)->create(), FeedbackReason::Place)],
]);

it('deletes what is left of a city nobody searches in', function (array $columns, bool $isSent, int $left) {
    $listing = Listing::factory()->create(['created_at' => now()->subDays(200), 'published_at' => now()->subDays(200), ...$columns]);
    if ($isSent) {
        Decision::factory()->for($listing)->create(['sent_at' => now()->subDays(95)]);
    }

    $this->artisan('listings:prune');

    expect(Listing::count())->toBe($left);
})->with([
    'read long ago' => [fn () => ['status' => 'active', 'last_checked_at' => now()->subDays(91)], false, 0],
    'never read' => [['status' => 'pending'], false, 0],
    'an old one, but read every day' => [fn () => ['status' => 'active', 'last_checked_at' => now()->subDay()], false, 1],
    'sent to somebody' => [fn () => ['status' => 'active', 'last_checked_at' => now()->subDays(91)], true, 1],
]);

it('lets a flat be offered again when its card has got stuck', function () {
    $listing = Listing::factory()->create(['status' => 'active', 'last_checked_at' => now()]);
    $decide = fn (array $columns, int $days = 4) => Decision::factory()->for($listing)->create($columns)->forceFill(['updated_at' => now()->subDays($days)])->save();
    $decide([]);
    $decide([], days: 1);
    $decide(['sent_at' => now()->subDays(4)]);
    $decide(['status' => DecisionStatus::Rejected]);

    $this->artisan('listings:prune');

    expect(Decision::count())->toBe(3);
});

it('goes through more than one part', function () {
    Listing::factory(501)->create(['created_at' => now()->subDays(100), 'published_at' => null, 'city_id' => City::factory()]);

    $this->artisan('listings:prune');

    expect(Listing::count())->toBe(0);
});
