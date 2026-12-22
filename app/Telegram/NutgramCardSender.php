<?php

namespace App\Telegram;

use App\Models\Decision;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/**
 * A card is one message: the main photo, the text under it and a button.
 */
final class NutgramCardSender implements CardSender
{
    private const BAD_REQUEST = 400;

    /** Telegram answers only after it has downloaded the photo */
    private const TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly Nutgram $bot,
        private readonly ListingCard $card,
    ) {}

    public function send(Decision $decision): int
    {
        $message = $this->photo($decision) ?? $this->bot->sendMessage(
            text: $this->card->text($decision),
            chat_id: $decision->search->user->telegram_id,
            parse_mode: ParseMode::HTML,
            reply_markup: $this->buttons($decision),
        );

        return $message->message_id ?? throw new RuntimeException('Telegram did not return the sent message');
    }

    /**
     * Telegram downloads the photo from the site itself, and refuses the whole message if it cannot.
     *
     * @return Message|null null when there is no photo or Telegram did not take it
     */
    private function photo(Decision $decision): ?Message
    {
        $photo = $decision->listing->photo_urls[0] ?? null;
        if ($photo === null) {
            return null;
        }

        try {
            return $this->bot->sendPhoto(
                photo: $photo,
                chat_id: $decision->search->user->telegram_id,
                caption: $this->card->text($decision),
                parse_mode: ParseMode::HTML,
                reply_markup: $this->buttons($decision),
                clientOpt: ['timeout' => self::TIMEOUT_SECONDS],
            );
        } catch (TelegramException $e) {
            if ($e->getCode() !== self::BAD_REQUEST) {
                throw $e;
            }

            report($e);

            return null;
        }
    }

    private function buttons(Decision $decision): InlineKeyboardMarkup
    {
        $listing = $decision->listing;

        return (new InlineKeyboardMarkup)->addRow(
            new InlineKeyboardButton(__('card.open', ['site' => $listing->source->label()]), url: $listing->url),
        );
    }
}
