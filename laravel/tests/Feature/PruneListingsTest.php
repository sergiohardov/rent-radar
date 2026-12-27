<?php

use App\Feedback\FeedbackReason;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\ModelCall;
use App\Questions\Answer;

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

it('goes through more than one part', function () {
    Listing::factory(501)->create(['created_at' => now()->subDays(100), 'published_at' => null, 'city_id' => City::factory()]);

    $this->artisan('listings:prune');

    expect(Listing::count())->toBe(0);
});
