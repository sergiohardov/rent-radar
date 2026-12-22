<?php

namespace App\Jobs;

use App\Models\Decision;
use App\Telegram\BotBlocked;
use App\Telegram\CardSender;
use App\Telegram\TooManyMessages;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one card to the owner of the search. It is apart from the matching, so
 * when Telegram fails, only the sending is tried again.
 */
class SendCard implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram's limit is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    public function __construct(
        public readonly Decision $decision,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(CardSender $sender): void
    {
        $user = $this->decision->search->user;

        // The job may run twice, the card must not come twice. And the chat may have closed meanwhile
        if ($this->decision->sent_at !== null || ! $user->isReachable()) {
            return;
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
