<?php

namespace App\Services\Listings;

use App\Enums\SourceName;
use App\Models\Feed;
use App\Models\Listing;
use App\Services\Logging\MaskSecrets;
use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\Lun\LunSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final class CheckCards
{
    /** On one site, for all its cities together. Not as many as there is time for, but as many as we may ask */
    private const PER_MINUTE = 20;

    /** So many cards in a row that cannot be read, in whatever city, mean the site, not the cards */
    public const FAILURES_TO_PAUSE = 5;

    private const PAUSE_MINUTES = 15;

    /** Each try is later than the one before, so this many take half a day */
    private const TRIES_OF_MISSING = 8;

    public function __construct(
        private readonly StoreListing $store,
    ) {}

    public function run(SourceName $site, Carbon $deadline): void
    {
        // After a pause a site has all its tries again, not a single one
        Feed::where('source', $site)->where('paused_until', '<=', now())->update(['paused_until' => null, 'card_failures' => 0]);
        $feeds = Feed::inUse()->where('source', $site)->whereNotNull('baseline_at')->whereNull('paused_until')->get()->keyBy('city_id');
        if ($feeds->isEmpty() || ! $site->hasCatalogue()) {
            return;
        }
        // The same for all its cities: it is one site that refuses
        $failuresInRow = (int) $feeds->max('card_failures');
        $due = $feeds->map(fn (Feed $feed) => Listing::where('source', $site)->where('city_id', $feed->city_id)
            ->where('next_check_at', '<=', now())->limit(self::PER_MINUTE));
        // New ones before those gone from the list: after a break in the city there are hundreds of the
        // latter, and a sent card is read once more anyway
        $urgent = $this->inTurn($due->map(fn (Builder $cards) => (clone $cards)
            ->where(fn (Builder $q) => $q->whereNotNull('requested_at')->orWhere('missing', true)->orWhere('status', '!=', 'active'))
            ->orderByRaw('requested_at IS NULL')->orderBy('missing')->orderByDesc('created_at')->orderBy('next_check_at')->orderBy('id')->get()))
            // Somebody waits for these
            ->sortBy(fn (Listing $card) => $card->requested_at === null)->values();
        $planned = $this->inTurn($due->map(fn (Builder $cards) => (clone $cards)
            ->whereNull('requested_at')->where('missing', false)->where('status', 'active')
            ->orderBy('next_check_at')->orderBy('id')->get()));

        // Six urgent, fourteen regular. Either may use the other's spare slots.
        $cards = $urgent->take(6)->concat($planned)->concat($urgent->skip(6));
        $minute = now()->format('YmdHi');
        foreach ($cards as $card) {
            $seconds = $deadline->getTimestamp() - now()->getTimestamp();
            if ($seconds < 1 || now()->format('YmdHi') !== $minute) {
                break;
            }
            $feed = $feeds->get($card->city_id);
            if ($feed === null) {
                continue;
            }
            $budget = "card-reads:{$site->value}:{$minute}";
            Cache::add($budget, 0, 120);
            if (Cache::increment($budget) > self::PER_MINUTE) {
                break;
            }
            try {
                $timeout = min($seconds, 10);
                $raw = $site === SourceName::DimRia
                    ? app(DimRiaSource::class)->check((int) $card->external_id, $feed->params['city_id'], $timeout)
                    : app(LunSource::class)->check($card->external_id, $timeout);
                $this->store->checked($feed, $card, $raw);
                if ($failuresInRow > 0) {
                    $failuresInRow = 0;
                    Feed::where('source', $site)->update(['card_failures' => 0]);
                }
            } catch (Throwable $e) {
                report($e);
                $failures = $card->check_failures + 1;
                if ($card->missing && $failures >= self::TRIES_OF_MISSING) {
                    // Neither in the list nor by its own link: there is no such flat any more
                    $this->store->checked($feed, $card, null);

                    continue;
                }
                $card->update(['check_failures' => $failures, 'last_error' => Str::limit(MaskSecrets::in($e->getMessage()), 200),
                    'next_check_at' => now()->addMinutes(min(360, 5 * 2 ** min(7, $failures - 1)))]);
                $isPause = ++$failuresInRow >= self::FAILURES_TO_PAUSE;
                Feed::where('source', $site)->update([
                    'card_failures' => $failuresInRow,
                    'last_error' => Str::limit(MaskSecrets::in(class_basename($e).': '.$e->getMessage()), 950),
                    'paused_until' => $isPause ? now()->addMinutes(self::PAUSE_MINUTES) : null,
                ]);
                if ($isPause) {
                    break;
                }
            }
        }
    }

    /**
     * The first card of every city, then the second one: a city that has just been added has thousands
     * of them, and the others must not wait for it.
     *
     * @param  Collection<int, EloquentCollection<int, Listing>>  $cities
     * @return Collection<int, Listing>
     */
    private function inTurn(Collection $cities): Collection
    {
        return $cities
            ->flatMap(fn (EloquentCollection $cards) => $cards->map(fn (Listing $card, int $turn) => ['turn' => $turn, 'card' => $card])->all())
            ->sortBy('turn')
            ->pluck('card')
            ->values();
    }
}
