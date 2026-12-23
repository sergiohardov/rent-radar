<?php

namespace App\Telegram;

use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;

/**
 * The button "my search": what the bot is looking for.
 */
class MySearchHandler
{
    public function __construct(
        private readonly SearchSummary $summary,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        $search = User::firstWhere('telegram_id', $bot->userId())?->search;

        $bot->sendMessage(
            $search === null ? __('search.none') : $this->summary->text($search),
            parse_mode: ParseMode::HTML,
            reply_markup: Menu::keyboard(),
        );
    }
}
