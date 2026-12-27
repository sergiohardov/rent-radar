<?php

use App\Contracts\ListingSource;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\FoundListing;
use App\Services\Sources\Lun\LunSource;
use App\Services\Sources\Olx\OlxSource;
use App\Services\Sources\RawListing;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/*
 * What every source adapter promises, whatever the site. A new adapter adds
 * a row: its class, the params of one city and the fake of its saved answers.
 */
dataset('sources', [
    'DIM.RIA' => [DimRiaSource::class, ['state_id' => 12, 'city_id' => 12], 'fakeDimRia'],
    'ЛУН' => [LunSource::class, ['geo_id' => 10016589], 'fakeLun'],
    'OLX' => [OlxSource::class, ['region_id' => 9, 'city_id' => 62], 'fakeOlx'],
]);

it('sends nothing until the listings are read', function (string $class, array $params, string $fake) {
    $fake();

    $source = app($class);
    expect($source)->toBeInstanceOf(ListingSource::class);

    $source->fetch($params);

    Http::assertNothingSent();
})->with('sources');

it('refuses to read without a city, before any request', function (string $class) {
    Http::fake();

    expect(fn () => app($class)->fetch([]))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([DimRiaSource::class, LunSource::class, OlxSource::class]);

it('fails on an answer that is not a list of listings', function (string $class, array $params) {
    // a bot check must not look like a city without flats
    Http::fake(['*' => Http::response('<html>Just a moment...</html>')]);

    expect(fn () => [...app($class)->fetch($params)])->toThrow(UnexpectedResponse::class, 'Just a moment');
})->with('sources');

it('fails when the site refuses', function (string $class, array $params) {
    Http::fake(['*' => Http::response('Forbidden', 403)]);

    expect(fn () => [...app($class)->fetch($params)])->toThrow(RequestException::class);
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
