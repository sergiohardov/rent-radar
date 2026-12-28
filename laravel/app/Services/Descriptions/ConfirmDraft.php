<?php

namespace App\Services\Descriptions;

use App\Enums\DecisionStatus;
use App\Jobs\MatchListing;
use App\Jobs\ShowResults;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\SearchDraft;
use Illuminate\Support\Facades\DB;

/**
 * Turns a draft the person has agreed with into a search, or changes the search it was made
 * from. Until this moment the bot looks for flats as before.
 */
final class ConfirmDraft
{
    /** Cards wait for the end of a change for minutes. An older one was left unsent for another reason, say a pause */
    private const WAITING_HOURS = 1;

    /**
     * @return Search|null null when there is nothing to confirm, say after a second quick press,
     *                     or when the person has got a search another way: they have one
     */
    public function confirm(SearchDraft $draft): ?Search
    {
        return DB::transaction(function () use ($draft) {
            // The second of two presses waits here and then finds no draft
            $draft = SearchDraft::lockForUpdate()->find($draft->id);
            if ($draft?->description === null || $draft->city === null || $draft->unclearPlace() !== null) {
                return null;
            }

            if ($draft->search === null && $draft->user->search()->exists()) {
                return null;
            }

            // The same row on a change: the cards already sent belong to it
            $search = $draft->search ?? new Search(['user_id' => $draft->user_id]);
            $search->fill([
                ...$draft->description->conditions(),
                'city_id' => $draft->city->id,
                'text' => $draft->text,
                'started_at' => now(),
                'remaining' => ShowResults::PAGE,
            ])->save();

            $this->saveWishes($search, $draft->description);
            $search->places()->delete();
            $search->places()->saveMany($draft->description->search($draft->city)->places);
            $this->matchWaitingAgain($search);
            $search->clearUnsentCatalogDecisions();
            $draft->delete();

            return $search->refresh();
        });
    }

    private function saveWishes(Search $search, Description $description): void
    {
        // All anew, so that they keep the order of the description
        $search->wishes()->delete();

        foreach ($description->wishes as $wish) {
            // By the question, not by the number: a new question may have appeared since the reading
            $criterion = Criterion::firstOrCreate(['question' => $wish->question]);
            $search->wishes()->firstOrCreate(['criterion_id' => $criterion->id], [
                'wish' => $wish->wish,
                'expected' => $wish->expected,
                'required' => $wish->required,
            ]);
        }
    }

    /**
     * Flats whose cards waited for the end of the change suited the old conditions. Without
     * the decision their jobs leave the queue, and the new conditions decide once more.
     */
    private function matchWaitingAgain(Search $search): void
    {
        $waiting = $search->decisions()
            ->with('listing')
            ->where('status', DecisionStatus::Approved)
            ->whereNull('sent_at')
            ->where('created_at', '>', now()->subHours(self::WAITING_HOURS))
            ->get();

        foreach ($waiting as $decision) {
            $decision->delete();
            // For this search only, and with its time: a general check looks for what is newer than the change
            MatchListing::dispatch($decision->listing, $search->id, $search->started_at?->getTimestamp());
        }
    }
}
