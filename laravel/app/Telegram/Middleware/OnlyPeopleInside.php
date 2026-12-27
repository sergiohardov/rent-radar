<?php

namespace App\Telegram\Middleware;

use App\Models\User;
use App\Telegram\CurrentUser;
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

        $user = User::firstWhere('telegram_id', $bot->userId());

        if ($user === null) {
            $bot->sendMessage(__('bot.closed'));

            return;
        }

        CurrentUser::remember($bot, $user);
        $next($bot);
    }
}
