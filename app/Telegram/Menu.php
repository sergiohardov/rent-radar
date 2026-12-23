<?php

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

/**
 * The buttons under the message field. They come with a message and stay until another one changes them.
 */
final class Menu
{
    public static function keyboard(): ReplyKeyboardMarkup
    {
        return (new ReplyKeyboardMarkup(resize_keyboard: true, is_persistent: true))
            ->addRow(new KeyboardButton(__('bot.menu.my_search')));
    }
}
