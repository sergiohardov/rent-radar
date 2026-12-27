<?php

namespace App\Console\Commands;

use App\Mail\HealthMail;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Notices what nobody would: a site that does not answer or gives nothing new, and jobs that have
 * failed for good. Tries the jobs once more and writes to the admin, once a day about each trouble.
 */
class CheckHealth extends Command
{
    /** One failure is usual, the next poll works */
    private const FAILURES = 3;

    private const SILENT_HOURS = 1;

    /** Even at night there is something new in a city, so the format of the site has changed */
    private const NOTHING_NEW_HOURS = 24;

    protected $signature = 'health:check';

    protected $description = 'Write to the admin about sites that are silent and jobs that have failed';

    public function handle(): int
    {
        $troubles = array_values(array_filter([...$this->silentFeeds(), $this->failedJobs()]));
        if ($troubles === []) {
            return self::SUCCESS;
        }

        foreach ($troubles as $trouble) {
            $this->warn($trouble);
            Log::warning($trouble);
        }

        $email = Settings::current()->technical_email;
        if ($email !== null) {
            Mail::to($email)->queue(new HealthMail($troubles));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string|null>
     */
    private function silentFeeds(): array
    {
        return array_values(Feed::inUse()->with('city')->get()->map(function (Feed $feed): ?string {
            $late = Listing::where('source', $feed->source)->where('city_id', $feed->city_id)
                ->where('status', 'active')->where('last_checked_at', '<', now()->subDay())->exists();
            if ($late || $feed->card_failures >= 5) {
                return $this->isNews("cards:{$feed->id}") ? (string) __('admin.health_mail.cards', ['site' => $feed->source->label(), 'city' => $feed->city->name, 'count' => $feed->card_failures]) : null;
            }
            $isFailing = $feed->failures >= self::FAILURES && ($feed->last_success_at?->lt(now()->subHours(self::SILENT_HOURS)) ?? true);
            $last = Listing::where('source', $feed->source)->where('city_id', $feed->city_id)->latest('id')->value('created_at');
            $isEmpty = ! $isFailing && $last !== null && $last->lt(now()->subHours(self::NOTHING_NEW_HOURS));

            if (! $isFailing && ! $isEmpty) {
                // The next trouble is a new one
                Cache::forget("silent-feed:{$feed->id}");

                return null;
            }

            return $this->isNews("silent-feed:{$feed->id}") ? (string) __($isFailing ? 'admin.health_mail.fails' : 'admin.health_mail.empty', [
                'site' => "{$feed->source->label()}, {$feed->city->name}",
                'count' => $feed->failures,
                'error' => $feed->last_error,
                'hours' => self::NOTHING_NEW_HOURS,
            ]) : null;
        })->all());
    }

    /**
     * A job is tried a few times in minutes, and a site or Telegram may be down for longer. So once
     * more later, and if it fails again, a person has to look.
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

    private function isNews(string $trouble): bool
    {
        return Cache::add($trouble, true, now()->addDay());
    }
}
