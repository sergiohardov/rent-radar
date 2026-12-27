<?php

namespace App\Jobs;

use App\Enums\EuroTwoRoomChoice;
use App\Models\Feed;
use App\Models\Listing;
use App\Models\Search;
use App\Services\Matching\FieldFilter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/** Read from the catalogue in the worker. The webhook only records a page request. */
class ShowResults implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const PAGE = 5;

    public int $uniqueFor = 180;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly int $searchId) {}

    public function uniqueId(): string
    {
        return (string) $this->searchId;
    }

    public function handle(FieldFilter $filter): void
    {
        $search = Search::active()->with('places.place.city', 'places.place.names')->find($this->searchId);
        if (! $search || ! $search->remaining || $search->user->isBusyWithSearch()) {
            return;
        }
        $feeds = Feed::where('city_id', $search->city_id)->where('enabled', true)->whereNotNull('baseline_at')->pluck('source');
        if ($feeds->isEmpty()) {
            return;
        }
        $query = Listing::select(['id', 'city_id', 'original_key', 'title', 'description', 'street', 'district', 'complex', 'text_places', 'price', 'currency', 'rooms', 'area', 'floor', 'floors_total'])
            ->where('city_id', $search->city_id)->whereIn('source', $feeds)
            ->where('status', 'active')->where('last_checked_at', '>=', now()->subHours(48))
            ->whereDoesntHave('decisions', fn (Builder $q) => $q->where('search_id', $search->id))
            ->orderByDesc('published_at')->orderByDesc('id');
        // Only narrow the candidates when SQL cannot discard an unknown field or a different currency.
        if ($search->price_max !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('price')->orWhereNull('currency')
                ->orWhere('currency', '!=', $search->price_currency)->orWhere('price', '<=', $search->price_max));
        }
        if ($search->rooms_min !== null) {
            $min = $search->rooms_min === 2 && $search->euro_two_room === EuroTwoRoomChoice::Flag ? 1 : $search->rooms_min;
            $query->where(fn (Builder $q) => $q->whereNull('rooms')->orWhere('rooms', '>=', $min));
        }
        if ($search->rooms_max !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('rooms')->orWhere('rooms', '<=', $search->rooms_max));
        }
        $query->whereNotExists(fn ($duplicates) => $duplicates->selectRaw('1')->from('decisions')
            ->join('listings as other', 'other.id', '=', 'decisions.listing_id')
            ->where('decisions.search_id', $search->id)->whereColumn('other.original_key', 'listings.original_key'));
        $selected = [];
        $count = 0;
        $seen = [];
        $filter = $filter->forPass();
        foreach ($query->lazy(100) as $listing) {
            $listing->setRelation('city', $search->city);
            if ($listing->original_key && isset($seen[$listing->original_key])) {
                continue;
            }
            $result = $filter->check($search, $listing);
            if (! $result->passes()) {
                continue;
            }
            if ($listing->original_key) {
                $seen[$listing->original_key] = true;
            }
            $count++;
            if (count($selected) < $search->remaining) {
                $selected[] = $listing;
            }
        }
        $loading = Listing::where('city_id', $search->city_id)->whereIn('source', $feeds)
            ->where('status', 'pending')->where('check_failures', 0)->exists();
        if (! $selected && $loading) {
            return;
        }

        $saved = DB::transaction(function () use ($search, $selected, $loading) {
            $current = Search::active()->lockForUpdate()->find($search->id);
            if (! $current || $current->remaining !== $search->remaining || $current->started_at != $search->started_at) {
                return false;
            }
            foreach ($selected as $listing) {
                MatchListing::dispatch($listing->refresh(), $search->id, $search->started_at?->getTimestamp());
            }
            $current->update(['remaining' => $loading ? $current->remaining - count($selected) : 0]);

            return true;
        });
        if ($saved && $search->remaining === self::PAGE) {
            $bot = app(Nutgram::class);
            $bot->sendMessage(
                text: __('search.found', ['count' => $count]).($loading ? "\n".__('search.loading') : ''),
                chat_id: $search->user->telegram_id,
                reply_markup: $count > self::PAGE || $loading ? (new InlineKeyboardMarkup)->addRow(
                    new InlineKeyboardButton(__('search.buttons.more'), callback_data: "search:more:{$search->id}")
                ) : null,
            );
        }
    }
}
