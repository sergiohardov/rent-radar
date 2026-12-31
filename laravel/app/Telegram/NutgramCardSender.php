<?php

namespace App\Telegram;

use App\Contracts\CardSender;
use App\Exceptions\BotBlocked;
use App\Exceptions\TelegramDown;
use App\Exceptions\TooManyMessages;
use App\Models\Decision;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use JsonException;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * A card is one message: the main photo, the text under it and buttons.
 *
 * There is one for the whole queue run (a singleton): it remembers when it last wrote to each chat.
 */
final class NutgramCardSender implements CardSender
{
    /** Telegram answers only after it has downloaded the photo */
    private const TIMEOUT_SECONDS = 15;

    /** There is one worker for everybody, so it does not wait long for a Telegram that is not there */
    private const CONNECT_SECONDS = 5;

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
        } catch (TelegramException|NetworkException|JsonException $e) {
            throw match (true) {
                $e instanceof ConnectException => new TelegramDown($e->getMessage(), previous: $e),
                $this->mayHaveCome($e) => new TelegramDown($e->getMessage(), $this->countUnanswered($decision), $e),
                ! $e instanceof TelegramException => $e,
                $e->getCode() === 403 => new BotBlocked($e->getMessage(), previous: $e),
                $e->getCode() === 429 => new TooManyMessages((int) $e->getParameter('retry_after', 30)),
                default => $e,
            };
        }

        return $message->message_id ?? throw new RuntimeException('Telegram did not return the sent message');
    }

    /**
     * Telegram got the request, but nobody knows whether it has sent the card: there is no answer, its server
     * has failed, or instead of an answer came a page of another server or a half of it.
     */
    private function mayHaveCome(Throwable $e): bool
    {
        return match (true) {
            $e instanceof NetworkException => true,
            $e instanceof TelegramException => $e->getCode() >= 500,
            // The other codes are about a text that cannot be sent at all
            default => in_array($e->getCode(), [JSON_ERROR_SYNTAX, JSON_ERROR_CTRL_CHAR], true),
        };
    }

    private function countUnanswered(Decision $decision): int
    {
        Cache::add($this->unanswered($decision), 0, now()->addDays(2));

        return (int) Cache::increment($this->unanswered($decision));
    }

    private function unanswered(Decision $decision): string
    {
        return "unanswered-card:{$decision->id}";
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
     * Telegram downloads the photo from the site itself, and refuses the whole message if it cannot. That may
     * take so long that its answer is late. A card that has gone without an answer goes next time without the
     * photo: with it the answer would be late again, and the person would get one card many times.
     *
     * @return Message|null null when there is no photo or Telegram did not take it
     */
    private function photo(Decision $decision): ?Message
    {
        $photo = $decision->listing->photo_urls[0] ?? null;
        if ($photo === null || Cache::has($this->unanswered($decision))) {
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
                clientOpt: ['timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => self::CONNECT_SECONDS],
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
