<?php

namespace App\Jobs;

use App\Models\Search;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Tells how many flats a search has found, before their cards. It is apart from the search itself:
 * when Telegram fails, only the message is tried again.
 */
class TellResults implements ShouldQueue
{
    use Queueable;

    /** Waiting for Telegram's limit or for the person is not a failure, so failures are counted, not tries */
    public int $maxExceptions = 3;

    /** Seconds before another try after a failure, and before looking again whether the person has finished */
    public int $backoff = 60;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  int  $count  suitable flats that have not been sent, 0 when there is nothing more to show
     * @param  bool  $isCollecting  the city is still being read, so there may be more of them
     */
    public function __construct(
        public readonly Search $search,
        public readonly int $count,
        public readonly bool $isCollecting,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(Nutgram $bot): void
    {
        $user = $this->search->user;
        if ($this->search->isPaused() || ! $user->isReachable()) {
            return;
        }

        // The message would push away the one where they change the search
        if ($user->isBusyWithSearch()) {
            $this->release($this->backoff);

            return;
        }

        try {
            $bot->sendMessage($this->text(), chat_id: $user->telegram_id, reply_markup: $this->buttons());
        } catch (TelegramException $e) {
            match ($e->getCode()) {
                403 => $user->markBotBlocked(),
                429 => $this->release((int) $e->getParameter('retry_after', 30)),
                default => throw $e,
            };
        }
    }

    private function text(): string
    {
        if ($this->count === 0) {
            return __('search.nothing');
        }

        return __('search.found', ['count' => $this->count]).($this->isCollecting ? "\n".__('search.loading') : '');
    }

    private function buttons(): ?InlineKeyboardMarkup
    {
        if ($this->count <= ShowResults::PAGE && ! $this->isCollecting) {
            return null;
        }

        return (new InlineKeyboardMarkup)->addRow(
            new InlineKeyboardButton(__('search.buttons.more'), callback_data: "search:more:{$this->search->id}"),
        );
    }
}
