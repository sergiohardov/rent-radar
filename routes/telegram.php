<?php

// What the bot answers to. Loaded by Nutgram, like web.php is loaded by Laravel

/** @var Nutgram $bot */

use App\Telegram\RejectBlockedUsers;
use App\Telegram\StartHandler;
use SergiX44\Nutgram\Nutgram;

// Every message goes through this first
$bot->middleware(RejectBlockedUsers::class);

// The only door to the bot. An invite link opens it with "/start <code>"
$bot->onCommand('start', StartHandler::class);
$bot->onCommand('start {code}', StartHandler::class);

// Log the error and let the webhook return 200: on a 500 Telegram would send
// the same message again and again
$bot->onException(function (Nutgram $bot, Throwable $e) {
    report($e);
});
