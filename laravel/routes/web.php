<?php

use App\Models\Decision;
use App\Services\Sources\SourceCheck;
use App\Telegram\BotAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use SergiX44\Nutgram\Nutgram;

// Telegram sends every message here. It is not a browser: no session, no CSRF token
Route::post('/telegram/webhook', fn (Nutgram $bot) => $bot->run())
    ->withoutMiddleware('web')
    ->name('telegram.webhook');

// Reading the status never contacts a third party.
Route::get('/up/sources', fn () => response()->json(
    Cache::get(SourceCheck::key(), ['checked_at' => null]),
))->withoutMiddleware('web');

Route::get('/', function () {
    $username = app(BotAccount::class)->username();
    $bot = is_string($username) && preg_match('/^[a-zA-Z0-9_]{5,32}$/D', $username) ? $username : null;
    $recent = Decision::whereNotNull('sent_at')->orderByDesc('sent_at')
        ->limit(3)->get(['sent_at']);

    return view('home', compact('bot', 'recent'));
})->withoutMiddleware('web');
