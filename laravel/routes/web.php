<?php

use App\Services\Sources\SourceCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use SergiX44\Nutgram\Nutgram;

// Telegram sends every message here. It is not a browser: no session, no CSRF token
Route::post('/telegram/webhook', fn (Nutgram $bot) => $bot->run())
    ->withoutMiddleware('web')
    ->name('telegram.webhook');

// Reading the status never contacts a third party.
Route::get('/up/sources', fn () => response()->json(
    Cache::get(SourceCheck::KEY, ['checked_at' => null]),
))->withoutMiddleware('web');
