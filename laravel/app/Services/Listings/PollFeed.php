<?php

namespace App\Services\Listings;

use App\Enums\PollOutcome;
use App\Enums\SourceName;
use App\Models\Feed;
use App\Services\Sources\FoundListing;
use App\Services\Sources\Lun\LunSource;
use App\Services\Sources\RawListing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads one feed from the newest listing down to the mark left by the last
 * full read, saves what is new and keeps the feed's polling state.
 *
 * The mark is a few listing ids, not a time: sites do not sort strictly by
 * the publish date, and some do not give it at all.
 */
final class PollFeed
{
    /** Ids remembered from the top: if one listing is removed, the others still mark the place */
    public const MARK_SIZE = 5;

    /**
     * Listings in a row, none of them new, that end the read after the mark. New ones
     * may still follow it: one was skipped as unfinished and is ready now, one came late,
     * or a listing of the mark was raised to the top
     */
    public const AFTER_MARK = 10;

    /** The first poll has no mark to stop at: it takes this many of the newest listings */
    public const FIRST_POLL_LIMIT = 40;

    /**
     * Later polls read down to the mark. This many listings without it mean that the mark
     * is gone, say all its listings were removed: reading on would take old listings for new
     */
    public const LIMIT = 200;

    /** As many characters as the last_error column holds */
    private const ERROR_LENGTH = 1000;

    public function __construct(
        private readonly StoreListing $store,
    ) {}

    /**
     * @param  Carbon  $deadline  when to stop reading, whatever is left
     */
    public function poll(Feed $feed, Carbon $deadline): PollResult
    {
        $startedAt = now();
        if ($feed->source === SourceName::Lun) {
            $feed->baseline_at ??= $startedAt->copy()->startOfSecond();
            $feed->save();
        }
        $mark = $feed->read_until_ids ?? [];
        $limit = $mark === [] ? self::FIRST_POLL_LIMIT : self::LIMIT;
        $top = [];
        $read = $new = 0;
        // null until the mark is met, then how many listings in a row were already saved
        $afterMark = null;
        $outcome = PollOutcome::Complete;

        try {
            foreach (app($feed->source->adapter())->fetch($feed->params) as $found) {
                $read++;
                $isNew = $this->saveIfNew($found, $feed);
                $new += (int) $isNew;

                if (count($top) < self::MARK_SIZE) {
                    $top[] = $found->externalId;
                }

                if ($afterMark !== null) {
                    $afterMark = $isNew ? 0 : $afterMark + 1;
                } elseif (in_array($found->externalId, $mark, true)) {
                    $afterMark = 0;
                }

                // Each check ends the loop before the next listing is asked for
                if ($afterMark === self::AFTER_MARK) {
                    break;
                }
                if ($read >= $limit) {
                    $outcome = match (true) {
                        $mark === [] => PollOutcome::FirstPoll,
                        $afterMark === null || $isNew => PollOutcome::PossibleGap,
                        default => PollOutcome::Complete,
                    };
                    break;
                }
                if (now()->greaterThanOrEqualTo($deadline)) {
                    $outcome = PollOutcome::OutOfTime;
                    break;
                }
            }
        } catch (Throwable $e) {
            // One broken site or feed must not stop the others; the log keeps the whole trace
            report($e);
            $feed->last_error = Str::limit(class_basename($e).': '.$e->getMessage(), self::ERROR_LENGTH, end: '');
            $feed->failures++;
            $outcome = PollOutcome::Failed;
        }

        // A failure of this page is not a failure of the poll: what is new has been read
        if ($feed->source === SourceName::Lun && $outcome !== PollOutcome::Failed && $deadline->getTimestamp() - now()->getTimestamp() >= 9) {
            $sweep = rescue(fn (): PollResult => $this->sweep($feed));
            $read += $sweep->read ?? 0;
            $new += $sweep->new ?? 0;
        }

        if ($outcome->movesMark() && $top !== []) {
            $feed->read_until_ids = $top;
        }
        if ($outcome === PollOutcome::PossibleGap) {
            Log::warning("Feed {$feed->id} ({$feed->source->value}): stopped at the limit of {$read} listings, possible gap");
        }
        if ($outcome !== PollOutcome::Failed) {
            $feed->last_success_at = $startedAt;
            $feed->failures = 0;
        }
        // After a failure too: a broken site is asked again on the usual interval, not every minute
        $feed->next_poll_at = $startedAt->copy()->addMinutes($feed->interval_minutes);
        $feed->save();

        return new PollResult($outcome, $read, $new);
    }

    /**
     * ЛУН sometimes inserts new listings below the mark, so every poll reads one older page as well.
     * The first pass fills the catalogue without a burst of alerts.
     */
    private function sweep(Feed $feed): PollResult
    {
        // Its first pass comes once after somebody has begun to search in the city
        $key = "lun-sweep:{$feed->id}:".$feed->baseline_at?->getTimestamp();
        [$page, $isFirstPass] = Cache::get($key, [2, true]);
        $items = app(LunSource::class)->page($feed->params['geo_id'], $page);
        $new = 0;
        foreach ($items as $found) {
            $listing = $found->read();
            $new += (int) ($listing !== null && $this->save($listing, $feed, isSaved: false, isFirstPass: $isFirstPass));
        }
        // Longer than the site may be down: without this a new listing would be taken for an old one
        Cache::put($key, $items === [] || $page >= 99 ? [2, false] : [$page + 1, $isFirstPass], now()->addMonth());

        return new PollResult(PollOutcome::Complete, count($items), $new);
    }

    /**
     * A saved listing is known by its id, and the site is not asked for the rest. When it has
     * come whole in the list, it may have changed since then: its owner has raised it.
     *
     * @return bool whether the listing is new
     */
    private function saveIfNew(FoundListing $found, Feed $feed): bool
    {
        // A whole LUN card goes through fromList, which already finds out whether it is new.
        $isSaved = ! ($feed->source === SourceName::Lun && $found->isWhole)
            && $this->store->isSaved($feed->source, $found->externalId);
        if ($isSaved && ! $found->isWhole) {
            return false;
        }

        $listing = $found->read();

        return $listing !== null && $this->save($listing, $feed, $isSaved);
    }

    /**
     * A listing the database cannot hold, say with a too long address, is logged and
     * skipped: otherwise every poll would stop at it. Any other error stops the poll.
     *
     * @return bool whether the listing is new
     */
    private function save(RawListing $listing, Feed $feed, bool $isSaved, bool $isFirstPass = false): bool
    {
        try {
            if ($feed->source === SourceName::Lun) {
                return $this->store->fromList($feed, $listing, $isFirstPass);
            }
            if ($isSaved) {
                $this->store->update($listing);

                return false;
            }

            return $this->store->store($listing, $feed->city);
        } catch (QueryException $e) {
            // SQLSTATE class 22 is about the values themselves, not about the database
            if (! str_starts_with((string) $e->getCode(), '22')) {
                throw $e;
            }

            Log::error("Listing {$listing->url} is not saved: {$e->getPrevious()?->getMessage()}");

            return false;
        }
    }
}
