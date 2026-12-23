<?php

namespace App\Telegram;

use App\Models\User;
use LogicException;
use SergiX44\Nutgram\Nutgram;

/**
 * Who has written to the bot. OnlyPeopleInside finds them once, the handlers after it only ask.
 */
final class CurrentUser
{
    public static function remember(Nutgram $bot, User $user): void
    {
        $bot->set(User::class, $user);
    }

    public static function of(Nutgram $bot): User
    {
        $user = $bot->get(User::class);

        return $user instanceof User ? $user : throw new LogicException('The handler is outside of the OnlyPeopleInside group.');
    }
}
