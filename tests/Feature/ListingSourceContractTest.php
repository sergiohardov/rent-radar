<?php

use App\Sources\DimRia\DimRiaSource;
use App\Sources\FoundListing;
use App\Sources\ListingSource;
use App\Sources\RawListing;
use Illuminate\Support\Facades\Http;

/*
 * What every source adapter promises, whatever the site. A new adapter adds
 * a row: its class, the params of one city and the fake of its saved answers.
 */
dataset('sources', [
    'DIM.RIA' => [DimRiaSource::class, ['state_id' => 12, 'city_id' => 12], 'fakeDimRia'],
]);

it('sends nothing until the listings are read', function (string $class, array $params, string $fake) {
    $fake();

    $source = app($class);
    expect($source)->toBeInstanceOf(ListingSource::class);

    $source->fetch($params);

    Http::assertNothingSent();
})->with('sources');

it('returns listings with an id, a link and the site payload', function (string $class, array $params, string $fake) {
    $fake();

    $found = [...app($class)->fetch($params)];
    expect($found)->each->toBeInstanceOf(FoundListing::class);

    $listings = [];
    foreach ($found as $one) {
        $listing = $one->read();
        if ($listing !== null) {
            // the id from the list and the one that is saved are the same, or a saved listing would look new
            expect($listing->externalId)->toBe($one->externalId);
            $listings[] = $listing;
        }
    }

    expect($listings)->not->toBeEmpty()
        ->each->toBeInstanceOf(RawListing::class);

    foreach ($listings as $listing) {
        expect($listing->source)->toBe($listings[0]->source)
            ->and($listing->externalId)->not->toBe('')
            ->and($listing->url)->toStartWith('https://')
            ->and($listing->raw)->not->toBeEmpty();
    }

    $ids = array_column($listings, 'externalId');
    expect($ids)->toBe(array_values(array_unique($ids)));
})->with('sources');
