<?php

use App\Sources\DimRia\DimRiaSource;
use App\Sources\RawListing;
use App\Sources\UnexpectedResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

const ODESA = ['state_id' => 12, 'city_id' => 12];

/**
 * @param  array<string, mixed>  $params
 * @return list<RawListing>
 */
function readDimRia(array $params = ODESA, ?int $limit = null): array
{
    $listings = [];
    foreach (app(DimRiaSource::class)->fetch($params) as $found) {
        $listing = $found->read();
        if ($listing === null) {
            continue;
        }

        $listings[] = $listing;
        if (count($listings) === $limit) {
            break;
        }
    }

    return $listings;
}

it('asks for long-term rent of flats in the given city, newest first', function () {
    fakeDimRia(['count' => 0, 'items' => []]);

    readDimRia(['state_id' => 10, 'city_id' => 10]);

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://dom.ria.com/node/searchEngine/v2/?')
        && $request['category'] === 1
        && $request['realty_type'] === 2
        && $request['operation'] === 3
        && $request['state_id'] === 10
        && $request['city_id'] === 10
        && $request['sort'] === 'created_at'
        && $request['page'] === 0
        && $request['limit'] === 20);
});

it('refuses to read without a city, before any request', function (array $params) {
    Http::fake();

    expect(fn () => app(DimRiaSource::class)->fetch($params))
        ->toThrow(InvalidArgumentException::class, 'DIM.RIA needs state_id and city_id');

    Http::assertNothingSent();
})->with([
    'nothing' => [[]],
    'no region' => [['city_id' => 12]],
    'not a number' => [['state_id' => 12, 'city_id' => 'Одеса']],
]);

it('reads cards in the search order and skips those removed meanwhile', function () {
    fakeDimRia();

    // 20 ids in the search, 3 cards exist, 17 answer 404
    expect(array_column(readDimRia(), 'externalId'))->toBe(['34999109', '34998903', '34998875']);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://dom.ria.com/realty/data/34999109?lang_id=4');
});

it('skips a listing its owner is still filling in, and reads it once it is ready', function () {
    $unfinished = file_get_contents(__DIR__.'/../Fixtures/dimria/realty-35272766-unfinished.json');
    $ready = file_get_contents(__DIR__.'/../Fixtures/dimria/realty-34999109.json');

    Http::fake([
        'dom.ria.com/node/*' => Http::response(['count' => 2, 'items' => [35272766, 34998875]]),
        'dom.ria.com/realty/data/35272766*' => Http::sequence()->push($unfinished)->push($ready),
        'dom.ria.com/realty/data/34998875*' => Http::response(file_get_contents(__DIR__.'/../Fixtures/dimria/realty-34998875.json')),
    ]);

    expect(array_column(readDimRia(), 'externalId'))->toBe(['34998875'])
        ->and(readDimRia())->toHaveCount(2);
});

it('gives the ids of a page without requesting the cards', function () {
    fakeDimRia();

    $ids = [];
    foreach (app(DimRiaSource::class)->fetch(ODESA) as $found) {
        $ids[] = $found->externalId;
    }

    expect($ids)->toHaveCount(20)
        ->and($ids)->toContain('34999109', '34998903', '34998875');
    // two pages of the search, the second one empty
    Http::assertSentCount(2);
});

it('requests a card only when it is read', function () {
    fakeDimRia();

    readDimRia(limit: 1);

    // the search and the first card, nothing more
    Http::assertSentCount(2);
});

it('reads the next page after a full one and stops after a short one', function () {
    fakeDimRia();

    readDimRia();

    // page 0 is full, so page 1 is asked for; it is empty, so there is no page 2
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'searchEngine') && $request['page'] === 1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'searchEngine') && $request['page'] === 2);
});

it('fails on a search answer without ids', function () {
    Http::fake(['dom.ria.com/*' => Http::response('<html>Технічні роботи</html>')]);

    readDimRia();
})->throws(UnexpectedResponse::class, 'Source [dimria] returned an unexpected response (200): Технічні роботи');

it('fails on a card answer without a listing', function () {
    Http::fake([
        'dom.ria.com/node/*' => Http::response(['count' => 1, 'items' => [34999109]]),
        'dom.ria.com/realty/*' => Http::response(['error' => 'busy']),
    ]);

    readDimRia();
})->throws(UnexpectedResponse::class);

it('fails on a blocked search', function () {
    Http::fake(['dom.ria.com/*' => Http::response('Forbidden', 403)]);

    readDimRia();
})->throws(RequestException::class);
