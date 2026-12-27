<?php

namespace App\Telegram\Handlers;

use App\Telegram\CurrentUser;
use App\Telegram\Menu;
use SergiX44\Nutgram\Nutgram;

/**
 * A message that is not a command or a button of the menu. After a complaint it is a comment to it. While the person is creating
 * a search, it is about that search. Otherwise the bot does not understand it and gives a hint.
 */
class OtherMessageHandler
{
    public function __construct(
        private readonly DraftHandler $draft,
        private readonly FeedbackHandler $feedback,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        if ($this->feedback->takeComment($bot)) {
            return;
        }

        $user = CurrentUser::of($bot);
        $draft = $user->searchDraft;

        if ($draft !== null) {
            $this->draft->answer($bot, $draft);

            return;
        }

        $bot->sendMessage(
            __($user->search()->exists() ? 'bot.hint.my_search' : 'bot.hint.create_search'),
            reply_markup: Menu::keyboard($user),
        );
    }
}
