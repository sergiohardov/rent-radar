<?php

use Illuminate\Support\Facades\Route;
use SergiX44\Nutgram\Nutgram;

Route::get('/', function () {
    return view('welcome');
});

// Telegram sends every message here. It is not a browser: no session, no CSRF token
Route::post('/telegram/webhook', fn (Nutgram $bot) => $bot->run())
    ->withoutMiddleware('web')
    ->name('telegram.webhook');
