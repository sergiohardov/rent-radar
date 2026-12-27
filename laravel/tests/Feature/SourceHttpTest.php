<?php

use App\Services\Sources\SourceHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const SITE = 'https://flatfy.ua/api/realties?geo_id=1&page=2';

it('gives up on a site after 15 seconds and asks for JSON', function () {
    $options = app(SourceHttp::class)->request()->getOptions();

    expect($options['timeout'])->toBe(15)
        ->and($options['headers']['Accept'])->toBe('application/json');
});

it('asks a site directly when there is no relay', function () {
    Http::fake();

    app(SourceHttp::class)->requestFromUkraine()->get(SITE);

    Http::assertSent(fn (Request $request) => $request->url() === SITE && ! $request->hasHeader('X-Relay-Key'));
});

it('asks through the relay and keeps the key out of the address', function () {
    config(['sources.relay' => ['url' => 'https://relay.test/relay.php', 'key' => 'secret-key']]);
    Http::fake();

    app(SourceHttp::class)->requestFromUkraine()->get('https://flatfy.ua/api/realties', ['geo_id' => 1, 'page' => 2]);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://relay.test/relay.php?url='.rawurlencode(SITE)
        && $request->header('X-Relay-Key') === ['secret-key']);
});

it('does not send the key to the other sites', function () {
    config(['sources.relay' => ['url' => 'https://relay.test/relay.php', 'key' => 'secret-key']]);
    Http::fake();

    app(SourceHttp::class)->request()->get('https://dom.ria.com/');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://dom.ria.com/' && ! $request->hasHeader('X-Relay-Key'));
});

it('does not forward a relay key on a redirect', function () {
    config(['sources.relay' => ['url' => 'https://relay.test/relay.php', 'key' => 'secret-key']]);
    expect(app(SourceHttp::class)->requestFromUkraine()->getOptions()['allow_redirects'])->toBeFalse();
});

it('refuses plaintext relay URLs outside local development', function () {
    config(['sources.relay' => ['url' => 'http://relay.test/relay.php', 'key' => 'secret-key']]);
    expect(fn () => app(SourceHttp::class)->requestFromUkraine())->toThrow(InvalidArgumentException::class);
});
