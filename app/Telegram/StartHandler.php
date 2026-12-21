<?php

namespace App\Telegram;

use SergiX44\Nutgram\Nutgram;

class StartHandler
{
    public function __invoke(Nutgram $bot): void
    {
        $bot->sendMessage(__('bot.start'));
    }
}
