<?php

namespace App\Telegram\Middleware;

use App\Models\User;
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
        $user = User::firstWhere('telegram_id', $bot->userId());

        if ($user?->isBlocked()) {
            $bot->sendMessage(__('bot.blocked'));

            return;
        }

        $next($bot);
    }
}
