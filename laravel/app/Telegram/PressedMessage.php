<?php

namespace App\Telegram;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The message whose button was pressed: it changes in place, and no new one comes.
 */
final class PressedMessage
{
    public static function edit(Nutgram $bot, string $text, ?InlineKeyboardMarkup $buttons = null): void
    {
        try {
            $bot->editMessageText($text, parse_mode: ParseMode::HTML, reply_markup: $buttons);
        } catch (TelegramException $e) {
            // A second quick press: the first one has already changed the message
            if (! str_contains($e->getMessage(), 'message is not modified')) {
                throw $e;
            }
        }
    }
}
