<?php

namespace App\Jobs;

use App\Enums\DecisionStatus;
use App\Models\Decision;
use App\Models\Search;
use DateTimeInterface;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Tells how many cards of a page have been sent and how many flats are left. The button for the rest is
 * under this message, so it comes after the cards: it stands in the queue behind them and waits until
 * something has come of each. When Telegram fails, only the message is tried again.
 */
class TellResults implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram or for the person is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** Seconds before another try after a failure, and before looking again whether the person has finished */
    public int $backoff = 60;

    public bool $deleteWhenMissingModels = true;

    /** The worker does not leave when the queue is empty, so the message comes soon after the last card */
    public const LOOK_AGAIN_SECONDS = 5;

    /** Usually the cards take from one to three. One that cannot be read may take hours, it comes later */
    public const WAIT_MINUTES = 10;

    private readonly int $waitUntil;

    /**
     * @param  list<int>  $listings  the flats of the page
     * @param  int  $left  suitable flats besides them. Their wishes have not been checked
     * @param  bool  $isCollecting  the city is still being read, so nobody knows how many are left
     * @param  int|null  $started  when the search was started: after a change this page is of no interest
     */
    public function __construct(
        public readonly Search $search,
        public readonly array $listings,
        public readonly int $left,
        public readonly bool $isCollecting,
        public readonly ?int $started,
    ) {
        $this->waitUntil = now()->addMinutes(self::WAIT_MINUTES)->getTimestamp();
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(Nutgram $bot): void
    {
        $user = $this->search->user;
        if ($this->search->isPaused() || ! $user->isReachable() || $this->search->started_at?->getTimestamp() !== $this->started) {
            return;
        }

        // The message would push away the one where they change the search
        if ($user->isBusyWithSearch()) {
            $this->release($this->backoff);

            return;
        }

        // While Telegram cannot be reached, the cards wait too, and this message must not come before them
        $isWaiting = now()->getTimestamp() < $this->waitUntil || Cache::has(SendCard::CARDS_WAIT);
        if ($isWaiting && $this->isOnTheWay()) {
            $this->release(self::LOOK_AGAIN_SECONDS);

            return;
        }

        try {
            $bot->sendMessage($this->text(), chat_id: $user->telegram_id, reply_markup: $this->buttons());
        } catch (ConnectException) {
            $this->release($this->backoff);
        } catch (TelegramException $e) {
            match ($e->getCode()) {
                403 => $user->markBotBlocked(),
                429 => $this->release((int) $e->getParameter('retry_after', 30)),
                default => throw $e,
            };
        }
    }

    /**
     * Whether a card of the page may still come: the model reads the flat, or the site is asked once more
     * whether it is free. A flat that is not suitable after that has no decision or a rejected one.
     */
    private function isOnTheWay(): bool
    {
        return $this->decisions()->where('status', DecisionStatus::Approved)->whereNull('sent_at')->exists();
    }

    private function text(): string
    {
        $sent = $this->decisions()->whereNotNull('sent_at')->count();

        return match (true) {
            $this->isCollecting => __('search.page.collecting'),
            // The time is over, and nobody knows yet whether they suit
            $sent === 0 && $this->isOnTheWay() => __('search.page.late'),
            $sent === 0 && $this->left === 0 => __('search.nothing'),
            $sent === 0 => __('search.page.none', ['left' => $this->left]),
            $this->left === 0 => __('search.page.last', ['sent' => $sent]),
            default => __('search.page.sent', ['sent' => $sent, 'left' => $this->left]),
        };
    }

    /**
     * @return HasMany<Decision, Search>
     */
    private function decisions(): HasMany
    {
        return $this->search->decisions()->whereIn('listing_id', $this->listings);
    }

    private function buttons(): ?InlineKeyboardMarkup
    {
        if ($this->left === 0 && ! $this->isCollecting) {
            return null;
        }

        return (new InlineKeyboardMarkup)->addRow(
            new InlineKeyboardButton(__('search.buttons.more'), callback_data: "search:more:{$this->search->id}"),
        );
    }
}
