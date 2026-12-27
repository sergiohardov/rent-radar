<?php

namespace App\Telegram;

use App\Models\User;
use LogicException;
use SergiX44\Nutgram\Nutgram;

/**
 * The sender of the current update, loaded once by the global middleware.
 */
final class CurrentUser
{
    public static function load(Nutgram $bot): ?User
    {
        $user = User::firstWhere('telegram_id', $bot->userId());
        $bot->set(User::class, $user);

        return $user;
    }

    public static function get(Nutgram $bot): ?User
    {
        $user = $bot->get(User::class);

        return $user instanceof User ? $user : null;
    }

    public static function of(Nutgram $bot): User
    {
        return self::get($bot) ?? throw new LogicException('The handler is outside of the OnlyPeopleInside group.');
    }

    public static function forget(Nutgram $bot): void
    {
        $bot->delete(User::class);
    }
}
