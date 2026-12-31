<?php

namespace App\Console\Commands;

use App\Jobs\SendCard;
use App\Mail\HealthMail;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Settings;
use App\Services\Listings\CheckCards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * Notices what nobody would: a site that does not answer or gives nothing new, a Telegram that is down,
 * jobs that have failed for good and jobs nobody takes. Tries the failed ones once more and writes to the
 * admin, once a day about each trouble.
 */
class CheckHealth extends Command
{
    /** One failure is usual, the next poll works */
    private const FAILURES = 3;

    private const SILENT_HOURS = 1;

    /** Even at night there is something new in a city, so the format of the site has changed */
    private const NOTHING_NEW_HOURS = 24;

    /** Every card is read once a day, a little later when there is much to read. After 48 hours it is not shown to people */
    private const LATE_CARD_HOURS = 36;

    /** The queue is emptied every minute. Such a wait means too many jobs, or that nobody takes them */
    private const LATE_JOB_MINUTES = 10;

    /** For less than that the cards just come a little later */
    private const TELEGRAM_DOWN_MINUTES = 60;

    protected $signature = 'health:check';

    protected $description = 'Write to the admin about sites and Telegram that are silent and jobs that have failed or wait too long';

    public function handle(): int
    {
        $lateQueue = $this->lateQueue();
        $troubles = array_values(array_filter([...$this->silentFeeds(), $this->silentTelegram(), $this->failedJobs(), $lateQueue]));
        if ($troubles === []) {
            return self::SUCCESS;
        }

        foreach ($troubles as $trouble) {
            $this->warn($trouble);
            Log::warning($trouble);
        }

        $email = Settings::current()->technical_email;
        if ($email !== null) {
            // A letter about the queue must not wait in it
            $lateQueue === null
                ? Mail::to($email)->queue(new HealthMail($troubles))
                : Mail::to($email)->send(new HealthMail($troubles));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string|null>
     */
    private function silentFeeds(): array
    {
        return array_values(Feed::inUse()->with('city')->get()
            ->flatMap(fn (Feed $feed): array => [$this->silence($feed), $this->unreadCards($feed)])
            ->all());
    }

    /**
     * The list of a site: it does not answer, or there is nothing new in it.
     */
    private function silence(Feed $feed): ?string
    {
        $isFailing = $feed->failures >= self::FAILURES && ($feed->last_success_at?->lt(now()->subHours(self::SILENT_HOURS)) ?? true);
        $last = Listing::where('source', $feed->source)->where('city_id', $feed->city_id)->latest('id')->value('created_at');
        $isEmpty = ! $isFailing && $last !== null && $last->lt(now()->subHours(self::NOTHING_NEW_HOURS));

        return $this->news("silent-feed:{$feed->id}", match (true) {
            $isFailing => 'fails',
            $isEmpty => 'empty',
            default => null,
        }, $feed, $feed->failures);
    }

    /**
     * The cards are read apart from the list: they fail one after another, or there are too many
     * of them for a day. A single card that cannot be read is not a trouble of the site.
     */
    private function unreadCards(Feed $feed): ?string
    {
        $since = now()->subHours(self::LATE_CARD_HOURS);
        // After a break in the city all the cards are old, and reading them again takes most of a day
        $isLate = $feed->baseline_at?->lt($since) && Listing::where('source', $feed->source)->where('city_id', $feed->city_id)
            ->where('status', 'active')->where('check_failures', 0)->where('last_checked_at', '<', $since)->exists();

        return $this->news("cards:{$feed->id}", match (true) {
            $feed->card_failures >= CheckCards::FAILURES_TO_PAUSE => 'cards',
            $isLate => 'cards_late',
            default => null,
        }, $feed, $feed->card_failures);
    }

    /**
     * @param  string|null  $trouble  a key in admin.health_mail, null when all is well
     */
    private function news(string $key, ?string $trouble, Feed $feed, int $failures): ?string
    {
        if ($trouble === null) {
            // The next trouble is a new one
            Cache::forget($key);

            return null;
        }

        return $this->isNews($key) ? (string) __("admin.health_mail.{$trouble}", [
            'site' => "{$feed->source->label()}, {$feed->city->name}",
            'count' => $failures,
            'error' => $feed->last_error,
            'hours' => $trouble === 'empty' ? self::NOTHING_NEW_HOURS : self::LATE_CARD_HOURS,
        ]) : null;
    }

    /**
     * The cards wait for it in the queue and do not fail, so nothing else tells about it.
     */
    private function silentTelegram(): ?string
    {
        $since = Cache::get(SendCard::TELEGRAM_DOWN_SINCE);
        $minutes = $since === null ? 0 : intdiv(now()->getTimestamp() - $since, 60);

        return $minutes >= self::TELEGRAM_DOWN_MINUTES && $this->isNews('telegram-down')
            ? (string) __('admin.health_mail.telegram', ['minutes' => $minutes])
            : null;
    }

    /**
     * A job is tried a few times in minutes, and a site may be down for longer. So once more later, and
     * if it fails again, a person has to look.
     */
    private function failedJobs(): ?string
    {
        $lost = 0;
        foreach (DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->get(['uuid', 'payload']) as $job) {
            $class = json_decode($job->payload, true)['displayName'] ?? '';
            // It has already done what can be done without its result
            if (method_exists($class, 'failed')) {
                continue;
            }

            Cache::add("retried-job:{$job->uuid}", true, now()->addWeek())
                ? $this->callSilently('queue:retry', ['id' => [$job->uuid]])
                : $lost++;
        }

        return $lost > 0 && $this->isNews('failed-jobs') ? (string) __('admin.health_mail.jobs', ['count' => $lost]) : null;
    }

    /**
     * People wait for the cards and the answers behind these jobs.
     */
    private function lateQueue(): ?string
    {
        $since = Queue::connection()->creationTimeOfOldestPendingJob();
        $minutes = $since === null ? 0 : intdiv(now()->getTimestamp() - $since, 60);

        return $minutes >= self::LATE_JOB_MINUTES && $this->isNews('late-queue')
            ? (string) __('admin.health_mail.queue', ['minutes' => $minutes])
            : null;
    }

    private function isNews(string $trouble): bool
    {
        return Cache::add($trouble, true, now()->addDay());
    }
}
