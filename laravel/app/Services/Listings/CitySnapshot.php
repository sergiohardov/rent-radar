<?php

namespace App\Services\Listings;

use App\Enums\PollOutcome;
use App\Models\Feed;
use App\Models\Listing;
use App\Services\Logging\MaskSecrets;
use App\Services\Sources\DimRia\DimRiaSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class CitySnapshot
{
    public function __construct(private readonly DimRiaSource $source) {}

    public function poll(Feed $feed, Carbon $deadline): PollResult
    {
        try {
            $ids = $this->source->snapshot($feed->params, $deadline);

            return DB::transaction(function () use ($feed, $ids) {
                $at = now()->startOfSecond();
                $feed->baseline_at ??= $at;
                $feed->last_success_at = $at;
                $feed->failures = 0;
                $feed->last_error = null;
                $feed->next_poll_at = $at->copy()->addMinutes($feed->interval_minutes);

                $city = Listing::where('source', $feed->source)->where('city_id', $feed->city_id);
                // An owner may correct the city of an existing listing. Keep the same
                // row and its delivery history, and confirm the move by reading the card.
                Listing::where('source', $feed->source)->where('city_id', '!=', $feed->city_id)
                    ->whereIn('external_id', $ids)->where('status', 'inactive')
                    ->update(['city_id' => $feed->city_id, 'next_check_at' => $at]);
                $known = Listing::where('source', $feed->source)->whereIn('external_id', $ids)->pluck('external_id')->all();
                $new = array_diff($ids, $known);
                // The cards are read in this order. A large city comes by the number of rooms, and without
                // sorting all its two-room flats would wait for hours: the newer a listing, the greater its id
                rsort($new);
                foreach (array_chunk($new, 500) as $chunk) {
                    $rows = [];
                    foreach ($chunk as $id) {
                        $rows[] = [
                            'city_id' => $feed->city_id, 'source' => $feed->source->value, 'external_id' => (string) $id,
                            'original_key' => "dimria:{$id}", 'url' => "https://dom.ria.com/uk/realty-{$id}.html",
                            'raw' => '[]', 'photo_urls' => '[]', 'status' => 'pending', 'created_at' => $at, 'updated_at' => $at, 'next_check_at' => $at,
                        ];
                    }
                    DB::table('listings')->insert($rows);
                }

                // The list schedules a read. Only a card can change availability.
                (clone $city)->whereNull('status')->update(['status' => 'pending', 'next_check_at' => $at]);
                $gone = (clone $city)->whereNotIn('external_id', $ids)->where('missing', false)->where('status', '!=', 'inactive');
                $back = (clone $city)->whereIn('external_id', $ids)->where('missing', true);
                foreach ([[$gone, true], [$back, false]] as [$listings, $missing]) {
                    // A card that cannot be read keeps the time of its next try
                    (clone $listings)->where('check_failures', 0)->update(['missing' => $missing, 'next_check_at' => $at]);
                    $listings->update(['missing' => $missing]);
                }
                (clone $city)->whereIn('external_id', $ids)->where('status', 'inactive')
                    ->whereNull('next_check_at')->update(['next_check_at' => $at]);
                // The last: a model that is saved already would not be saved again on the second try
                $feed->save();

                return new PollResult(PollOutcome::Complete, count($ids), count($new));
                // Another site saves its listings at the same time, and the database may stop one of the two
            }, attempts: 3);
        } catch (Throwable $e) {
            report($e);
            $feed->refresh();
            $feed->failures++;
            $feed->last_error = Str::limit(MaskSecrets::in(class_basename($e).': '.$e->getMessage()), 950);
            // The list has changed while it was read: once more at once. A site that refuses or does not
            // answer is asked on the usual interval, not every minute
            $isRefused = $e instanceof RequestException || $e instanceof ConnectionException;
            $feed->next_poll_at = now()->addMinutes($isRefused ? $feed->interval_minutes : 1);
            $feed->save();

            return new PollResult(PollOutcome::Failed, 0, 0);
        }
    }
}
