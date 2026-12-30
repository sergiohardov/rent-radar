<?php

// What the bot answers to. Loaded by Nutgram, like web.php is loaded by Laravel

/** @var Nutgram $bot */

use App\Exceptions\OutdatedButton;
use App\Telegram\Handlers\BotBlockHandler;
use App\Telegram\Handlers\DraftHandler;
use App\Telegram\Handlers\EditConditionsHandler;
use App\Telegram\Handlers\EditDraftHandler;
use App\Telegram\Handlers\FeedbackHandler;
use App\Telegram\Handlers\MorePhotosHandler;
use App\Telegram\Handlers\MySearchHandler;
use App\Telegram\Handlers\OtherMessageHandler;
use App\Telegram\Handlers\StartHandler;
use App\Telegram\Middleware\OnlyPeopleInside;
use App\Telegram\Middleware\RejectBlockedUsers;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;

// Every message goes through this first
$bot->middleware(RejectBlockedUsers::class);

// How often one person may write. It is checked before all the rest, so also for those without an invite.
// Nutgram warns once and then is silent until the time is over
$tooOften = function (Nutgram $bot, int $availableIn): void {
    $text = __('bot.too_often', ['minutes' => max(1, (int) ceil($availableIn / 60))]);

    match (true) {
        $bot->isCallbackQuery() => $bot->answerCallbackQuery(text: $text, show_alert: true),
        $bot->chat()?->isPrivate() === true => $bot->sendMessage($text),
        // The bot does not talk in groups
        default => null,
    };
};
$bot->throttle(30, 60, warningCallback: $tooOften);

// The only door to the bot, the rest is for people who have entered. An invite link opens it with "/start <code>"
$bot->onCommand('start', StartHandler::class)->throttle(5, 600, 'start', $tooOften);
$bot->onCommand('start {code}', StartHandler::class)->throttle(5, 600, 'start', $tooOften);

$bot->group(function (Nutgram $bot) {
    // A button of the menu sends its own text, as if the person wrote it
    $bot->onText(__('bot.menu.my_search'), MySearchHandler::class);
    $bot->onText(__('bot.menu.create_search'), [DraftHandler::class, 'create']);

    // The buttons under the search
    $bot->onCallbackQueryData('search:more:{id}', [MySearchHandler::class, 'more']);
    $bot->onCallbackQueryData('search:pause:{id}', [MySearchHandler::class, 'pause']);
    $bot->onCallbackQueryData('search:resume:{id}', [MySearchHandler::class, 'resume']);
    $bot->onCallbackQueryData('search:change:{id}', [DraftHandler::class, 'change']);
    $bot->onCallbackQueryData('search:delete:{id}', [MySearchHandler::class, 'askToDelete']);
    $bot->onCallbackQueryData('search:delete-yes:{id}', [MySearchHandler::class, 'delete']);
    $bot->onCallbackQueryData('search:delete-no:{id}', [MySearchHandler::class, 'keep']);

    // The buttons while a search is being created or changed
    $bot->onCallbackQueryData('draft:retry:{id}', [DraftHandler::class, 'retry']);
    $bot->onCallbackQueryData('draft:city:{id}:{cityId}', [DraftHandler::class, 'chooseCity']);
    $bot->onCallbackQueryData('draft:place:{id}:{placeId}', [DraftHandler::class, 'choosePlace']);
    $bot->onCallbackQueryData('draft:no-place:{id}:{version}', [DraftHandler::class, 'skipPlace']);
    $bot->onCallbackQueryData('draft:confirm:{id}:{version}', [DraftHandler::class, 'confirm']);
    $bot->onCallbackQueryData('draft:rewrite:{id}', [DraftHandler::class, 'rewrite']);
    $bot->onCallbackQueryData('draft:cancel:{id}', [DraftHandler::class, 'cancel']);

    // Changing the conditions by buttons, without the model
    $bot->onCallbackQueryData('draft:edit:{id}', EditDraftHandler::class);
    $bot->onCallbackQueryData('draft:edit-floor:{id}', [EditDraftHandler::class, 'floorAndArea']);
    $bot->onCallbackQueryData('draft:edit-city:{id}', [EditDraftHandler::class, 'city']);
    $bot->onCallbackQueryData('draft:to-city:{id}:{cityId}', [EditDraftHandler::class, 'toCity']);
    $bot->onCallbackQueryData('draft:rooms:{id}:{rooms}', [EditDraftHandler::class, 'rooms']);
    $bot->onCallbackQueryData('draft:price:{id}:{price}', [EditDraftHandler::class, 'price']);
    $bot->onCallbackQueryData('draft:floor:{id}:{floor}', [EditDraftHandler::class, 'floor']);
    $bot->onCallbackQueryData('draft:area:{id}:{area}', [EditDraftHandler::class, 'area']);

    // The same, but every condition is a button with its present value
    $bot->onCallbackQueryData('draft:conditions:{id}', EditConditionsHandler::class);
    $bot->onCallbackQueryData('draft:condition:{id}:{screen}', [EditConditionsHandler::class, 'open']);
    $bot->onCallbackQueryData('draft:set-rooms:{id}:{rooms}', [EditConditionsHandler::class, 'rooms']);
    $bot->onCallbackQueryData('draft:set-price:{id}:{price}', [EditConditionsHandler::class, 'price']);
    $bot->onCallbackQueryData('draft:set-floor:{id}:{floor}', [EditConditionsHandler::class, 'floor']);
    $bot->onCallbackQueryData('draft:set-area:{id}:{area}', [EditConditionsHandler::class, 'area']);
    $bot->onCallbackQueryData('draft:set-city:{id}:{cityId}', [EditConditionsHandler::class, 'city']);
    $bot->onCallbackQueryData('draft:drop-place:{id}:{version}:{number}', [EditConditionsHandler::class, 'dropPlace']);
    $bot->onCallbackQueryData('draft:wish:{id}:{version}:{number}', [EditConditionsHandler::class, 'wish']);
    $bot->onCallbackQueryData('draft:set-wish:{id}:{version}:{number}:{value}', [EditConditionsHandler::class, 'setWish']);

    // "The bot is wrong" under a card
    $bot->onCallbackQueryData('feedback:ask:{id}', FeedbackHandler::class);
    $bot->onCallbackQueryData('feedback:reason:{id}:{reason}', [FeedbackHandler::class, 'reason']);
    $bot->onCallbackQueryData('feedback:wish:{id}:{criterionId}', [FeedbackHandler::class, 'wish']);
    $bot->onCallbackQueryData('feedback:back:{id}', [FeedbackHandler::class, 'back']);
    $bot->onCallbackQueryData('feedback:cancel', [FeedbackHandler::class, 'cancel']);
    $bot->onCallbackQueryData('feedback:done', [FeedbackHandler::class, 'done']);

    // Any other message: the description the bot has asked for, or something it does not understand
    $bot->fallbackOn(UpdateType::MESSAGE, OtherMessageHandler::class);
})->middleware(OnlyPeopleInside::class);

// The buttons under a card
$bot->onCallbackQueryData('photos:{decisionId}', MorePhotosHandler::class);

// Not a message, so there is nothing to answer, even to someone whose access is closed
$bot->onMyChatMember(BotBlockHandler::class)->skipGlobalMiddlewares()->withoutThrottle();

// Not onException(OutdatedButton::class, ...): with a handler for one class Nutgram takes the
// name of the class for a pattern, and any error of Telegram breaks the webhook
$bot->onException(function (Nutgram $bot, Throwable $e) {
    // Not an error: the button itself tells the person why nothing happens
    if ($e instanceof OutdatedButton) {
        $bot->answerCallbackQuery(text: $e->getMessage());

        return;
    }

    // Log it and let the webhook return 200: on a 500 Telegram would send
    // the same message again and again
    report($e);
});
