<?php

namespace App\Jobs;

use App\Contracts\CardSender;
use App\Enums\DecisionStatus;
use App\Exceptions\BotBlocked;
use App\Exceptions\TelegramDown;
use App\Exceptions\TooManyMessages;
use App\Models\Decision;
use App\Models\Feed;
use App\Models\Search;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends one card to the owner of the search. It is apart from the matching, so
 * when Telegram fails, only the sending is tried again.
 */
class SendCard implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram or for the person is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** How often to look whether the person has finished with the search, the queue runs once a minute */
    private const WAIT_SECONDS = 60;

    /** Telegram may be down for hours. Every try takes seconds of the only worker, so they become rarer, up to this */
    private const LONGEST_WAIT_SECONDS = 300;

    /** The same when the card may have come each time: the wait doubles up to an hour */
    private const LONGEST_UNSURE_WAIT_SECONDS = 3600;

    /** So many of them take four hours. Two copies of a card are better than none, but there must be an end */
    private const UNANSWERED_TRIES = 10;

    /** In the cache, for health:check: when the cards stopped going. The first one that goes takes it away */
    public const TELEGRAM_DOWN_SINCE = 'telegram-down-since';

    /** In the cache, for TellResults: Telegram cannot be reached, and all the cards wait for a few minutes */
    public const CARDS_WAIT = 'cards-wait-for-telegram';

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    /** The person has deleted the search: there is nothing to send, and that is not a failure */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Decision $decision,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(CardSender $sender): void
    {
        $lock = Cache::lock("delivery:{$this->decision->search_id}:{$this->decision->listing_id}", 90);
        if (! $lock->get()) {
            $this->release(30);

            return;
        }
        try {
            if (! Decision::whereKey($this->decision->id)->exists()) {
                return;
            }
            $this->decision->refresh()->unsetRelations();
            $this->deliver($sender);
        } finally {
            $lock->release();
        }
    }

    private function deliver(CardSender $sender): void
    {
        $search = $this->decision->search;
        $user = $search->user;

        // The job may run twice, the card must not come twice. And meanwhile the search
        // may have been paused or the chat closed
        if ($this->decision->sent_at !== null) {
            return;
        }
        if ($search->isPaused() || ! $user->isReachable()) {
            $this->letGo();

            return;
        }

        // The person is changing the search: the card would push that message away
        if ($user->isBusyWithSearch()) {
            $this->release(self::WAIT_SECONDS);

            return;
        }

        if ($this->decision->status !== DecisionStatus::Approved) {
            return;
        }
        $listing = $this->decision->listing;
        if ($listing->status !== null) {
            if ($listing->status !== 'active' || $listing->city_id !== $search->city_id
                || ! Feed::where('source', $listing->source)->where('city_id', $listing->city_id)->where('enabled', true)->exists()) {
                $this->letGo();

                return;
            }
            if (! $listing->last_checked_at?->gte(now()->subMinutes(10))) {
                if (! $listing->requested_at) {
                    $listing->update(['requested_at' => now(), 'next_check_at' => $listing->check_failures ? $listing->next_check_at : now()]);
                }
                $this->release(self::WAIT_SECONDS);

                return;
            }
        }
        $sameFlat = $this->sentForAnotherSearch();
        if ($sameFlat !== null) {
            $this->decision->update($sameFlat->only('sent_at', 'telegram_message_id'));

            return;
        }

        try {
            $messageId = $sender->send($this->decision);
        } catch (BotBlocked) {
            $user->markBotBlocked();
            $this->letGo();

            return;
        } catch (TooManyMessages $e) {
            $this->release($e->retryAfter);

            return;
        } catch (TelegramDown $e) {
            $this->waitForTelegram($e);

            return;
        }

        $this->remember($messageId);
        Cache::forget(self::TELEGRAM_DOWN_SINCE);
    }

    private function waitForTelegram(TelegramDown $e): void
    {
        if ($e->unanswered >= self::UNANSWERED_TRIES) {
            $this->fail($e);

            return;
        }

        if ($e->unanswered === 0) {
            $wait = min(self::LONGEST_WAIT_SECONDS, self::WAIT_SECONDS * $this->attempts());
            // And the time to read the card again before it goes
            Cache::put(self::CARDS_WAIT, true, $wait + 3 * self::WAIT_SECONDS);
        } else {
            $wait = min(self::LONGEST_UNSURE_WAIT_SECONDS, self::WAIT_SECONDS * 2 ** ($e->unanswered - 1));
        }

        // Without the trace: in a day there may be thousands of them
        Log::warning("Telegram is down, card {$this->decision->id} waits for {$wait} seconds: {$e->getMessage()}");
        // It is gone by itself when nobody tries any more
        $since = Cache::get(self::TELEGRAM_DOWN_SINCE, now()->getTimestamp());
        Cache::put(self::TELEGRAM_DOWN_SINCE, $since, $wait + 10 * self::WAIT_SECONDS);

        $this->release($wait);
    }

    /**
     * The card is not sent and will not be. Without the decision the search may show the flat again,
     * with it the person would never see it. The flats of the old feeds are not shown again anyway.
     */
    private function letGo(): void
    {
        if ($this->decision->listing->status !== null) {
            $this->decision->delete();
        }
    }

    /**
     * While Telegram was taking the card, the person may have paused or changed the search, and that
     * deletes all that is not sent. This one is, so it comes back: its buttons lead to it.
     */
    private function remember(int $messageId): void
    {
        $sent = ['sent_at' => now(), 'telegram_message_id' => $messageId];
        if (Decision::whereKey($this->decision->id)->update($sent) > 0 || ! Search::whereKey($this->decision->search_id)->exists()) {
            return;
        }

        $this->decision->exists = false;
        $this->decision->fill($sent)->save();
    }

    /**
     * One flat is one card, even if it suits two searches of the same person.
     */
    private function sentForAnotherSearch(): ?Decision
    {
        return Decision::where('listing_id', $this->decision->listing_id)
            ->whereNotNull('sent_at')
            ->whereHas('search', fn (Builder $search) => $search->where('user_id', $this->decision->search->user_id))
            ->first();
    }
}
