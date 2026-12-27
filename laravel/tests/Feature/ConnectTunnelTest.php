<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;

it('gives Telegram the tunnel address and the secret token', function () {
    Http::fake(['cloudflared:2000/quicktunnel' => Http::response(['hostname' => 'some-words.trycloudflare.com'])]);

    $this->artisan('telegram:tunnel')->assertSuccessful();

    app(Nutgram::class)->assertReply('setWebhook', [
        'url' => 'https://some-words.trycloudflare.com/telegram/webhook',
        'secret_token' => md5(config('app.key')),
    ]);
});

it('explains how to start the tunnel when it is off', function () {
    Http::fake(fn () => throw new ConnectionException);

    $this->artisan('telegram:tunnel')
        ->expectsOutputToContain('docker compose --profile tunnel up -d')
        ->assertFailed();
});

it('does not send an empty address while the tunnel is starting', function () {
    Http::fake(['cloudflared:2000/quicktunnel' => Http::response(['hostname' => ''])]);

    $this->artisan('telegram:tunnel')->assertFailed();
});
