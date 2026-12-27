<?php

namespace App\Telegram;

use App\Contracts\CardSender;
use App\Exceptions\BotBlocked;
use App\Exceptions\TooManyMessages;
use App\Models\Decision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/**
 * A card is one message: the main photo, the text under it and buttons.
 *
 * There is one for the whole queue run (a singleton): it remembers when it last wrote to each chat.
 */
final class NutgramCardSender implements CardSender
{
    /** Telegram answers only after it has downloaded the photo */
    private const TIMEOUT_SECONDS = 15;

    /** Telegram allows about one message a second in one chat */
    private const PAUSE_MS = 1000;

    /** By Kyiv, from this hour to that one cards come without a sound */
    private const NIGHT_FROM = 23;

    private const NIGHT_TO = 8;

    /** @var array<int, Carbon> by chat */
    private array $lastSentAt = [];

    public function __construct(
        private readonly Nutgram $bot,
        private readonly ListingCard $card,
    ) {}

    public function send(Decision $decision): int
    {
        $this->pause($decision->search->user->telegram_id);

        try {
            $message = $this->photo($decision) ?? $this->text($decision);
        } catch (TelegramException $e) {
            throw match ($e->getCode()) {
                403 => new BotBlocked($e->getMessage(), previous: $e),
                429 => new TooManyMessages((int) $e->getParameter('retry_after', 30)),
                default => $e,
            };
        }

        return $message->message_id ?? throw new RuntimeException('Telegram did not return the sent message');
    }

    private function pause(int $chatId): void
    {
        $last = $this->lastSentAt[$chatId] ?? null;
        $left = $last === null ? 0 : self::PAUSE_MS - (int) $last->diffInMilliseconds(now());
        if ($left > 0) {
            Sleep::for($left)->milliseconds();
        }

        $this->lastSentAt[$chatId] = now();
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
                disable_notification: $this->isNight(),
                reply_markup: $this->buttons($decision),
                clientOpt: ['timeout' => self::TIMEOUT_SECONDS],
            );
        } catch (TelegramException $e) {
            if ($e->getCode() !== 400) {
                throw $e;
            }

            report($e);

            return null;
        }
    }

    private function text(Decision $decision): ?Message
    {
        return $this->bot->sendMessage(
            text: $this->card->text($decision),
            chat_id: $decision->search->user->telegram_id,
            parse_mode: ParseMode::HTML,
            disable_notification: $this->isNight(),
            reply_markup: $this->buttons($decision),
        );
    }

    private function isNight(): bool
    {
        $hour = now('Europe/Kyiv')->hour;

        return $hour >= self::NIGHT_FROM || $hour < self::NIGHT_TO;
    }

    private function buttons(Decision $decision): InlineKeyboardMarkup
    {
        $listing = $decision->listing;

        $buttons = [new InlineKeyboardButton(__('card.open', ['site' => $listing->siteName()]), url: $listing->url)];
        // An album cannot have buttons, so the card has one photo and the rest come on demand
        if (count($listing->photo_urls) > 1) {
            $buttons[] = new InlineKeyboardButton(__('card.more_photos'), callback_data: "photos:{$decision->id}");
        }

        return (new InlineKeyboardMarkup)
            ->addRow(...$buttons)
            ->addRow(new InlineKeyboardButton(__('feedback.button'), callback_data: "feedback:ask:{$decision->id}"));
    }
}
