<?php

namespace App\Descriptions;

use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchDraft;
use Illuminate\Support\Facades\DB;

/**
 * Turns a draft the person has agreed with into a search. From this moment the bot looks for flats.
 */
final class ConfirmDraft
{
    /**
     * @return Search|null null when there is nothing to confirm, say after a second quick press
     */
    public function confirm(SearchDraft $draft): ?Search
    {
        return DB::transaction(function () use ($draft) {
            // The second of two presses waits here and then finds no draft
            $draft = SearchDraft::lockForUpdate()->find($draft->id);
            if ($draft?->description === null || $draft->city === null) {
                return null;
            }

            $search = $draft->description->search($draft->city);
            $search->user_id = $draft->user_id;
            $search->city_id = $draft->city->id;
            $search->save();

            foreach ($draft->description->wishes as $wish) {
                // By the question, not by the number: a new question may have appeared since the reading
                $criterion = Criterion::firstOrCreate(['question' => $wish->question]);
                $search->wishes()->firstOrCreate(['criterion_id' => $criterion->id], [
                    'wish' => $wish->wish,
                    'expected' => $wish->expected,
                    'required' => $wish->required,
                ]);
            }

            $draft->delete();

            return $search->refresh();
        });
    }
}
