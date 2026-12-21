<?php

namespace App\Telegram;

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

class StartHandler
{
    public function __invoke(Nutgram $bot): void
    {
        $from = $bot->user();

        if ($from === null) {
            return;
        }

        $user = User::updateOrCreate(
            ['telegram_id' => $from->id],
            ['name' => trim("{$from->first_name} {$from->last_name}"), 'username' => $from->username],
        );

        $bot->sendMessage($user->wasRecentlyCreated
            ? __('bot.start')
            : __('bot.start_again', ['name' => $from->first_name]));
    }
}
