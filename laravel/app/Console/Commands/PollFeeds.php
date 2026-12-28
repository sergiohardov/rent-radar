<?php

namespace App\Console\Commands;

use App\Enums\PollOutcome;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Feed;
use App\Services\Listings\CheckCards;
use App\Services\Listings\CitySnapshot;
use App\Services\Listings\PollFeed;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * The scheduler runs it every minute for every site: polls the feeds whose time has come,
 * the most overdue first, then reads the cards while the time budget lasts.
 */
class PollFeeds extends Command
{
    /** Cron starts a new run every 60 seconds, and one slow answer of a site may come on top of this */
    private const BUDGET_SECONDS = 30;

    protected $signature = 'feeds:poll {source? : one site, e.g. dimria, all of them without it}';

    protected $description = 'Save new listings from the feeds whose time has come';

    public function handle(PollFeed $poll): int
    {
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        $source = $this->argument('source');
        $sites = $source === null ? SourceName::cases() : [SourceName::from($source)];
        // Once an hour is enough to count the days
        City::whereHas('searches', fn (Builder $search) => $search->active())
            ->where(fn (Builder $city) => $city->whereNull('last_searched_at')->orWhere('last_searched_at', '<', now()->subHour()))
            ->update(['last_searched_at' => now()]);
        Feed::whereIn('source', $sites)->whereNotNull('baseline_at')->whereNotIn('id', Feed::inUse()->select('id'))
            ->update(['baseline_at' => null, 'next_poll_at' => null, 'read_until_ids' => null]);
        $feeds = Feed::due()->whereIn('source', $sites)->where(fn ($query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now()))->with('city')->get();

        if ($feeds->isEmpty()) {
            $this->info('No feed is due.');
        }

        $failed = false;
        foreach ($feeds as $polled => $feed) {
            if (now()->greaterThanOrEqualTo($deadline)) {
                // they stay due, so the next minute starts with them
                $this->warn('Out of time, left for the next minute: '.trans_choice(':count feed|:count feeds', $feeds->count() - $polled));
                break;
            }

            $result = $feed->source === SourceName::DimRia
                ? app(CitySnapshot::class)->poll($feed, $deadline)
                : $poll->poll($feed, $deadline);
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

        foreach ($sites as $site) {
            app(CheckCards::class)->run($site, $deadline);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
