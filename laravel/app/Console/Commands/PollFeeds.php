<?php

namespace App\Console\Commands;

use App\Enums\PollOutcome;
use App\Models\Feed;
use App\Services\Listings\PollFeed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The scheduler runs it every minute: polls the feeds whose time has come,
 * the most overdue first, while the time budget lasts.
 */
class PollFeeds extends Command
{
    /**
     * Cron starts a new run every 60 seconds, and in the same run the queue
     * checks what this command has saved: routes/console.php splits the minute.
     */
    private const BUDGET_SECONDS = 30;

    protected $signature = 'feeds:poll';

    protected $description = 'Save new listings from the feeds whose time has come';

    public function handle(PollFeed $poll): int
    {
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        $feeds = Feed::due()->with('city')->get();

        if ($feeds->isEmpty()) {
            $this->info('No feed is due.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($feeds as $polled => $feed) {
            if (now()->greaterThanOrEqualTo($deadline)) {
                // they stay due, so the next minute starts with them
                $this->warn('Out of time, left for the next minute: '.trans_choice(':count feed|:count feeds', $feeds->count() - $polled));
                break;
            }

            $result = $poll->poll($feed, $deadline);
            $line = "{$feed->city->name}, {$feed->source->value}: {$result->read} read, {$result->new} new, {$result->outcome->value}";

            // The scheduler throws the command output away, so the log is where a poll leaves a trace
            if ($result->outcome === PollOutcome::Failed) {
                $failed = true;
                $this->error("{$line}: {$feed->last_error}");
                Log::error("Poll {$line}: {$feed->last_error}");
            } else {
                $this->info($line);
                Log::info("Poll {$line}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
