<?php

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

// In tests the container gives a fake bot: it records replies instead of calling Telegram

it('greets a person on /start', function () {
    app(Nutgram::class)->hearText('/start');

    $this->post('/telegram/webhook')->assertOk();

    app(Nutgram::class)->assertReplyText(__('bot.start'));
});

it('greets a person who opens an invite link', function () {
    app(Nutgram::class)->hearText('/start r5m8RhlyGMZ7')->reply()
        ->assertCalled('sendMessage')
        ->assertReplyText(__('bot.start'));
});

it('greets in Ukrainian', function () {
    expect(__('bot.start'))->toStartWith('Вітаю!');
});

it('accepts updates only with the secret token', function () {
    expect(config('nutgram.safe_mode'))->toBeTrue();
});

it('takes updates without a session and CSRF check', function () {
    $route = Route::getRoutes()->getByName('telegram.webhook');

    expect($route->excludedMiddleware())->toContain('web');
});

it('logs a failed reply and still answers Telegram with 200', function () {
    Exceptions::fake();
    app(Nutgram::class)
        ->willReceive([], ok: false)
        ->hearText('/start');

    $this->post('/telegram/webhook')->assertOk();

    Exceptions::assertReported(TelegramException::class);
});
