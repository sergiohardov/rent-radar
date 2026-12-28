<?php

namespace App\Console\Commands;

use App\Enums\DecisionStatus;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Three sites give more than a thousand listings a day, and an old one is of no use: the flat is
 * taken. First goes the answer of the site, it is the most of the size, then the listing with its
 * decisions and answers. What the model has cost stays.
 */
class PruneListings extends Command
{
    /** After this nobody maps a listing again */
    private const RAW_DAYS = 30;

    private const LISTING_DAYS = 90;

    /** A card is tried for a day, and once more for a day after a failure */
    private const UNSENT_DAYS = 3;

    /** By parts: one long query would hold the table while the poll wants to write */
    private const AT_ONCE = 500;

    protected $signature = 'listings:prune';

    protected $description = 'Delete old listings, and the answers of the sites a little earlier';

    public function handle(): int
    {
        $raw = $this->byParts(
            fn () => Listing::where('created_at', '<', now()->subDays(self::RAW_DAYS))->whereRaw("raw <> '[]'"),
            fn (Builder $listings) => $listings->update(['raw' => '[]']),
        );

        // Nobody will send these any more, and while they are here the flat is not offered again
        Decision::where('status', DecisionStatus::Approved)->whereNull('sent_at')->where('updated_at', '<', now()->subDays(self::UNSENT_DAYS))
            ->whereHas('listing', fn (Builder $listing) => $listing->whereNotNull('status'))->delete();

        $isSent = fn (Builder $decision) => $decision->whereNotNull('sent_at');
        $listings = $this->byParts(
            fn () => Listing::where(fn (Builder $rows) => $rows
                ->where(fn (Builder $inactive) => $inactive->where('status', 'inactive')->where('inactive_at', '<', now()->subDays(30))
                    ->whereDoesntHave('decisions', $isSent))
                // In a city nobody searches in the cards are not read, so nothing there becomes inactive
                ->orWhere(fn (Builder $forgotten) => $forgotten->whereIn('status', ['active', 'pending'])
                    ->whereRaw('COALESCE(last_checked_at, created_at) < ?', [now()->subDays(self::LISTING_DAYS)])
                    ->whereDoesntHave('decisions', $isSent))
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('status')->where('created_at', '<', now()->subDays(self::LISTING_DAYS))
                // Its owner still raises it: without it here it would come as a new one, with one more card
                    ->where(fn (Builder $query) => $query->whereNull('published_at')->orWhere('published_at', '<', now()->subDays(self::LISTING_DAYS)))))
                // An admin may still look at the complaint
                ->whereNotIn('id', Feedback::select('listing_id')->whereNotNull('listing_id')),
            fn (Builder $listings) => $listings->delete(),
        );

        $line = "Old listings deleted: {$listings}, answers of the sites: {$raw}";
        $this->info($line);
        Log::info($line);

        return self::SUCCESS;
    }

    /**
     * @param  callable(): Builder<Listing>  $find
     * @param  callable(Builder<Listing>): mixed  $change  after it they are not found any more
     */
    private function byParts(callable $find, callable $change): int
    {
        $count = 0;
        while (($ids = $find()->limit(self::AT_ONCE)->pluck('id'))->isNotEmpty()) {
            $change(Listing::whereKey($ids));
            $count += $ids->count();
        }

        return $count;
    }
}
