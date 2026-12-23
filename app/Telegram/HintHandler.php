<?php

namespace App\Telegram;

use SergiX44\Nutgram\Nutgram;

/**
 * Answers a message the bot does not understand, and gives the menu back if it is gone.
 */
class HintHandler
{
    public function __invoke(Nutgram $bot): void
    {
        $bot->sendMessage(__('bot.hint'), reply_markup: Menu::keyboard());
    }
}
