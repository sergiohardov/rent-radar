<?php

use App\Services\Sources\SourceCheck;
use Illuminate\Support\Facades\Http;

it('checks both sites once and publishes only availability', function () {
    Http::fake([
        '*searchEngine*' => Http::response(['items' => [13]]),
        '*realty/data*' => Http::response(['realty_id' => 13, 'description' => 'private']),
        '*flatfy*' => Http::response('unavailable', 403),
    ]);

    $this->getJson('/up/sources')->assertExactJson(['checked_at' => null]);
    Http::assertNothingSent();
    app()->call(new SourceCheck);
    app()->call(new SourceCheck);
    $this->getJson('/up/sources')->assertOk()->assertJson(['dimria' => true, 'lun' => false])
        ->assertJson(['errors' => ['lun' => 'http_403']])->assertJsonCount(4)->assertDontSee('private');
    Http::assertSentCount(3);
});

it('checks a LUN detail page as well as its feed and never shares response bodies', function (int $code, array|string $body, ?string $error) {
    Http::fake([
        '*searchEngine*' => Http::response(['items' => [13]]),
        '*realty/data*' => Http::response(['realty_id' => 13]),
        '*flatfy.ua/api/realties/11*' => Http::response($body, $code),
        '*flatfy*' => Http::response(['data' => [['id' => 11, 'section_id' => 2]]]),
    ]);
    app()->call(new SourceCheck);
    $response = $this->getJson('/up/sources')->assertJson(['dimria' => true, 'lun' => $error === null])
        ->assertDontSee('private');
    if ($error) {
        $response->assertJsonPath('errors.lun', $error);
    }
    Http::assertSentCount(4);
})->with([
    [200, ['data' => ['id' => 11, 'section_id' => 2, 'text' => 'private']], null],
    [200, '<html>private</html>', 'card_format'],
    [503, 'private', 'card_http_503'],
    [200, ['data' => ['id' => 123, 'section_id' => 2]], 'card_format'],
]);

it('distinguishes invalid list responses from connection errors', function () {
    Http::fake([
        '*searchEngine*' => Http::failedConnection(),
        '*flatfy*' => Http::response('<html>private</html>'),
    ]);
    app()->call(new SourceCheck);
    $this->getJson('/up/sources')->assertJson(['dimria' => false, 'lun' => false,
        'errors' => ['dimria' => 'connection', 'lun' => 'format']])->assertDontSee('private');
});

it('checks a configured relay even if a direct result was previously cached', function () {
    cache()->forever(SourceCheck::key(), ['checked_at' => 'earlier', 'lun' => false]);
    config(['sources.relay' => ['url' => 'https://relay.test/relay.php', 'key' => str_repeat('a', 64)]]);
    Http::fake([
        '*searchEngine*' => Http::response(['items' => [13]]),
        '*realty/data*' => Http::response(['realty_id' => 13]),
        'relay.test/*realties%2F11*' => Http::response(['data' => ['id' => 11, 'section_id' => 2]]),
        'relay.test/*' => Http::response(['data' => [['id' => 11, 'section_id' => 2]]]),
    ]);

    $this->getJson('/up/sources')->assertExactJson(['checked_at' => null]);
    app()->call(new SourceCheck);
    app()->call(new SourceCheck);
    $this->getJson('/up/sources')->assertJson(['dimria' => true, 'lun' => true])->assertJsonCount(3);
    Http::assertSentCount(4);
});
