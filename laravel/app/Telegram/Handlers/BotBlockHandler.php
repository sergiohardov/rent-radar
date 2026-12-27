<?php

namespace App\Telegram\Handlers;

use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberBanned;

/**
 * Telegram tells when a person blocks the bot and when they come back.
 */
class BotBlockHandler
{
    public function __invoke(Nutgram $bot): void
    {
        $change = $bot->chatMember();

        // The same update comes when someone adds the bot to a group or removes it: not about the person
        if ($change === null || ! $change->chat->isPrivate()) {
            return;
        }

        $user = User::firstWhere('telegram_id', $change->from->id);

        $change->new_chat_member instanceof ChatMemberBanned
            ? $user?->markBotBlocked()
            : $user?->markBotUnblocked();
    }
}
