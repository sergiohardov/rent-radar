<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * DIM.RIA answers from the saved responses in tests/Fixtures/dimria: the given
 * search page first, an empty page after it. Of the 20 ids in the saved search
 * three have saved cards; the rest answer 404, as listings removed meanwhile.
 *
 * @param  array<string, mixed>|null  $search
 */
function fakeDimRia(?array $search = null): void
{
    $search ??= json_decode(file_get_contents(__DIR__.'/Fixtures/dimria/search-odesa-rent-page-0.json'), true);

    Http::fake(function (Request $request) use ($search) {
        if (str_contains($request->url(), '/node/searchEngine/v2/')) {
            return Http::response($request['page'] === 0 ? $search : ['count' => 0, 'items' => []]);
        }

        $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $card = __DIR__."/Fixtures/dimria/realty-{$id}.json";

        return is_file($card) ? Http::response(file_get_contents($card)) : Http::response('Not Found', 404);
    });
}
