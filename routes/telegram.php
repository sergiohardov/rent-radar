<?php

// What the bot answers to. Loaded by Nutgram, like web.php is loaded by Laravel

/** @var Nutgram $bot */

use App\Telegram\BotBlockHandler;
use App\Telegram\CreateSearchHandler;
use App\Telegram\MorePhotosHandler;
use App\Telegram\MySearchHandler;
use App\Telegram\OnlyPeopleInside;
use App\Telegram\OtherMessageHandler;
use App\Telegram\RejectBlockedUsers;
use App\Telegram\StartHandler;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;

// Every message goes through this first
$bot->middleware(RejectBlockedUsers::class);

// The only door to the bot, the rest is for people who have entered. An invite link opens it with "/start <code>"
$bot->onCommand('start', StartHandler::class);
$bot->onCommand('start {code}', StartHandler::class);

$bot->group(function (Nutgram $bot) {
    // A button of the menu sends its own text, as if the person wrote it
    $bot->onText(__('bot.menu.my_search'), MySearchHandler::class);
    $bot->onText(__('bot.menu.create_search'), CreateSearchHandler::class);

    // The buttons under the search
    $bot->onCallbackQueryData('search:pause:{id}', [MySearchHandler::class, 'pause']);
    $bot->onCallbackQueryData('search:resume:{id}', [MySearchHandler::class, 'resume']);
    $bot->onCallbackQueryData('search:change:{id}', [CreateSearchHandler::class, 'change']);
    $bot->onCallbackQueryData('search:delete:{id}', [MySearchHandler::class, 'askToDelete']);
    $bot->onCallbackQueryData('search:delete-yes:{id}', [MySearchHandler::class, 'delete']);
    $bot->onCallbackQueryData('search:delete-no:{id}', [MySearchHandler::class, 'keep']);

    // The buttons under the description of a new search
    $bot->onCallbackQueryData('draft:retry:{id}', [CreateSearchHandler::class, 'retry']);
    $bot->onCallbackQueryData('draft:city:{id}:{cityId}', [CreateSearchHandler::class, 'chooseCity']);
    $bot->onCallbackQueryData('draft:confirm:{id}:{version}', [CreateSearchHandler::class, 'confirm']);
    $bot->onCallbackQueryData('draft:rewrite:{id}', [CreateSearchHandler::class, 'rewrite']);
    $bot->onCallbackQueryData('draft:cancel:{id}', [CreateSearchHandler::class, 'cancel']);

    // Any other message: the description the bot has asked for, or something it does not understand
    $bot->fallbackOn(UpdateType::MESSAGE, OtherMessageHandler::class);
})->middleware(OnlyPeopleInside::class);

// The buttons under a card
$bot->onCallbackQueryData('photos:{decisionId}', MorePhotosHandler::class);

// Not a message, so there is nothing to answer, even to someone whose access is closed
$bot->onMyChatMember(BotBlockHandler::class)->skipGlobalMiddlewares();

// Log the error and let the webhook return 200: on a 500 Telegram would send
// the same message again and again
$bot->onException(function (Nutgram $bot, Throwable $e) {
    report($e);
});
