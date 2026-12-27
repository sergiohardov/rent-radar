<?php

namespace App\Telegram;

use App\Models\User;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

/**
 * The buttons under the message field. They come with a message and stay until another one changes them.
 */
final class Menu
{
    /**
     * A person has one search, so there is one button: to create it or to see it.
     */
    public static function keyboard(User $user): ReplyKeyboardMarkup
    {
        $button = $user->search()->exists() ? 'my_search' : 'create_search';

        return (new ReplyKeyboardMarkup(resize_keyboard: true, is_persistent: true))
            ->addRow(new KeyboardButton(__("bot.menu.{$button}")));
    }
}
