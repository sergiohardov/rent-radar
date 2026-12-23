<?php

namespace App\Telegram;

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

/**
 * A message that is not a command or a button of the menu. While the person is creating
 * a search, it is about that search. Otherwise the bot does not understand it and gives a hint.
 */
class OtherMessageHandler
{
    public function __construct(
        private readonly CreateSearchHandler $create,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        $user = User::where('telegram_id', $bot->userId())->firstOrFail();
        $draft = $user->searchDraft;

        if ($draft !== null) {
            $this->create->describe($bot, $draft);

            return;
        }

        $bot->sendMessage(
            __($user->search()->exists() ? 'bot.hint.my_search' : 'bot.hint.create_search'),
            reply_markup: Menu::keyboard($user),
        );
    }
}
