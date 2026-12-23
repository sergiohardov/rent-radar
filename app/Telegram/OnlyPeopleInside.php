<?php

namespace App\Telegram;

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

/**
 * Runs before the handlers for people who have entered with an invite. The rest learn that they need one.
 */
class OnlyPeopleInside
{
    public function __invoke(Nutgram $bot, callable $next): void
    {
        // Anyone may add the bot to a group: a search is not for the eyes of others
        if (! $bot->chat()?->isPrivate()) {
            return;
        }

        if (User::where('telegram_id', $bot->userId())->doesntExist()) {
            $bot->sendMessage(__('bot.closed'));

            return;
        }

        $next($bot);
    }
}
