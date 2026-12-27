<?php

defined('RELAY_IN_TESTS') || define('RELAY_IN_TESTS', true);

require_once __DIR__.'/../../../deploy/relay/relay.php';

const RELAY_SECRET = '0123456789abcdef0123456789abcdef';

it('lets through the sites that need it', function (string $url) {
    expect(relay_refusal('GET', RELAY_SECRET, $url, RELAY_SECRET))->toBeNull();
})->with([
    'https://flatfy.ua/api/realties?geo_id=10016589&page=1',
    'https://www.olx.ua/api/v1/offers/?category_id=1760&limit=50',
]);

it('refuses without the key', function (string $key, string $secret) {
    expect(relay_refusal('GET', $key, 'https://flatfy.ua/', $secret))->toBe([403, 'wrong key']);
})->with([
    'wrong' => ['nope', RELAY_SECRET],
    'none' => ['', RELAY_SECRET],
    'the config is not filled in' => ['', ''],
    'the key is too short' => ['short', 'short'],
]);

it('refuses anything but the allowed sites', function (string $url) {
    expect(relay_refusal('GET', RELAY_SECRET, $url, RELAY_SECRET)[0])->toBe(400);
})->with([
    'another site' => 'https://example.com/',
    'only looks like one' => 'https://flatfy.ua.example.com/',
    'without encryption' => 'http://flatfy.ua/',
    'nothing' => '',
    'a file' => 'file:///etc/passwd',
    'with a login' => 'https://flatfy.ua@example.com/',
    'another port' => 'https://flatfy.ua:8443/',
]);

it('only reads', function () {
    expect(relay_refusal('POST', RELAY_SECRET, 'https://flatfy.ua/', RELAY_SECRET)[0])->toBe(405);
});
