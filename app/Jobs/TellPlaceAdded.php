<?php

namespace App\Jobs;

use App\Models\PlaceRequest;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

/**
 * Tells a person that the bot knows the place they have asked for. Their search stays as it is:
 * they have confirmed it without this place, and fewer flats would come as a surprise.
 */
class TellPlaceAdded implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram's limit or for the person is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** Seconds before another try after a failure, and before looking again whether the person has finished */
    public int $backoff = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly PlaceRequest $request,
        public readonly User $user,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(Nutgram $bot): void
    {
        if (! $this->user->isReachable()) {
            return;
        }

        // The message would push away the one where they describe or change a search
        if ($this->user->isBusyWithSearch()) {
            $this->release($this->backoff);

            return;
        }

        try {
            $bot->sendMessage(__('draft.place.added', ['mention' => $this->request->mention]), chat_id: $this->user->telegram_id);
        } catch (TelegramException $e) {
            match ($e->getCode()) {
                403 => $this->user->markBotBlocked(),
                429 => $this->release((int) $e->getParameter('retry_after', 30)),
                default => throw $e,
            };
        }
    }
}
