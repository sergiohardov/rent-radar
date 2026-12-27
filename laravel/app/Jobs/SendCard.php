<?php

namespace App\Jobs;

use App\Contracts\CardSender;
use App\Enums\DecisionStatus;
use App\Exceptions\BotBlocked;
use App\Exceptions\TooManyMessages;
use App\Models\Decision;
use App\Models\Feed;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Sends one card to the owner of the search. It is apart from the matching, so
 * when Telegram fails, only the sending is tried again.
 */
class SendCard implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram's limit or for the person is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** How often to look whether the person has finished with the search, the queue runs once a minute */
    private const WAIT_SECONDS = 60;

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
        if ($this->decision->sent_at !== null || $search->isPaused() || ! $user->isReachable()) {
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

            return;
        } catch (TooManyMessages $e) {
            $this->release($e->retryAfter);

            return;
        }

        $this->decision->update(['sent_at' => now(), 'telegram_message_id' => $messageId]);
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
