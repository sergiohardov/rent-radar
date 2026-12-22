<?php

namespace App\Jobs;

use App\Models\Decision;
use App\Telegram\CardSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one card to the owner of the search. It is apart from the matching, so
 * when Telegram fails, only the sending is tried again.
 */
class SendCard implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds before another try after a failure */
    public int $backoff = 60;

    public function __construct(
        public readonly Decision $decision,
    ) {}

    public function handle(CardSender $sender): void
    {
        // The job may run twice, the card must not come twice
        if ($this->decision->sent_at !== null) {
            return;
        }

        $messageId = $sender->send($this->decision);

        $this->decision->update(['sent_at' => now(), 'telegram_message_id' => $messageId]);
    }
}
