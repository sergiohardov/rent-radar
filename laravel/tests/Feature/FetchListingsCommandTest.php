<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('prints fresh listings of a city', function () {
    fakeDimRia();

    $this->artisan('sources:fetch dimria state_id=12 city_id=12')
        ->expectsOutputToContain('03.10 23:55')
        ->expectsOutputToContain('1 050 USD')
        ->expectsOutputToContain('19/26')
        ->expectsOutputToContain('вул. Генуезька, 1Ж корпус 1 · Аркадія')
        ->expectsOutputToContain('https://dom.ria.com/uk/realty-dolgosrochnaya-arenda-kvartira-odessa-arkadiya-genuezskaya-ulitsa-34998875.html')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'searchEngine')
        && $request['state_id'] === 12
        && $request['city_id'] === 12);
});

it('stops reading the site at the limit', function () {
    fakeDimRia();

    $this->artisan('sources:fetch dimria state_id=12 city_id=12 --limit=1')
        ->expectsOutputToContain('5 000 UAH')
        ->doesntExpectOutputToContain('11 490 UAH')
        ->assertSuccessful();

    // the search and one card: the limit ends the reading, not just the printing
    Http::assertSentCount(2);
});

it('says which sites it knows', function () {
    $this->artisan('sources:fetch sezam city_id=62')
        ->expectsOutputToContain('Unknown source [sezam]. Known: dimria, lun, olx')
        ->assertFailed();
});

it('refuses a param without a value', function () {
    $this->artisan('sources:fetch dimria state_id=12 city_id')
        ->expectsOutputToContain('Params go as name=value')
        ->assertFailed();
});

it('reports a site failure in one line', function () {
    Http::fake(['dom.ria.com/*' => Http::response('Forbidden', 403)]);

    $this->artisan('sources:fetch dimria state_id=12 city_id=12')
        ->expectsOutputToContain('dimria: RequestException')
        ->assertFailed();
});
