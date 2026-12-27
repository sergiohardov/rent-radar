<?php

use App\Matching\DecisionStatus;
use App\Models\Decision;
use App\Models\Feed;
use App\Models\Feedback;
use App\Models\Listing;
use App\Models\Search;
use Database\Seeders\DemoSeeder;

it('has invented flats to look at', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    expect(Listing::count())->toBe(6)
        ->and(Decision::whereNotNull('sent_at')->count())->toBe(2)
        ->and(Decision::where('status', DecisionStatus::Rejected)->sole()->reason)->toBe('Можна з котом: «без тварин»')
        ->and(Feedback::count())->toBe(1)
        // the bot does not look for them
        ->and(Search::active()->count())->toBe(0)
        ->and(Feed::due()->count())->toBe(0);
});

it('does not invent flats in production', function () {
    app()->detectEnvironment(fn () => 'production');

    app(DemoSeeder::class)->run();
})->throws(RuntimeException::class);
