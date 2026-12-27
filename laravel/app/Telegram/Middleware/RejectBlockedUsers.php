<?php

namespace App\Telegram\Middleware;

use App\Telegram\CurrentUser;
use SergiX44\Nutgram\Nutgram;

/**
 * Runs before every handler. $next is the next step: without calling it the message goes no further.
 */
class RejectBlockedUsers
{
    public function __invoke(Nutgram $bot, callable $next): void
    {
        if (! $bot->chat()?->isPrivate()) {
            return;
        }
        $user = CurrentUser::load($bot);

        try {
            if ($user?->isBlocked()) {
                $bot->sendMessage(__('bot.blocked'));

                return;
            }

            $next($bot);
        } finally {
            CurrentUser::forget($bot);
        }
    }
}
