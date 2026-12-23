<?php

namespace App\Descriptions;

use App\Ai\ModelFailed;
use App\Models\City;
use App\Models\SearchDraft;
use Illuminate\Support\Facades\Cache;

/**
 * Gives the text of a draft to the model and keeps in the draft what came of it.
 */
final class ReadDraft
{
    /** Longer than the model may think: a lock left by a crash must not stay for good */
    private const LOCK_SECONDS = 60;

    public function __construct(
        private readonly DescriptionReader $reader,
    ) {}

    /**
     * @param  string  $text  the description, or the one in the draft with an answer or a correction added to it
     */
    public function read(SearchDraft $draft, string $text): DraftOutcome
    {
        // A second press or message while the model thinks would be paid twice
        $lock = Cache::lock("read-draft:{$draft->id}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            return DraftOutcome::Busy;
        }

        try {
            return $this->understand($draft, $text);
        } catch (ModelFailed $e) {
            report($e);

            return DraftOutcome::Failed;
        } finally {
            $lock->release();
        }
    }

    private function understand(SearchDraft $draft, string $text): DraftOutcome
    {
        $isFirst = $draft->description === null;

        // Before the call: if it fails, the person does not write everything again
        if ($isFirst) {
            $draft->update(['text' => $text]);
        }

        $description = $this->reader->read($text);

        if (SearchDraft::whereKey($draft->id)->doesntExist()) {
            return DraftOutcome::Gone;
        }

        $outcome = match (true) {
            ! $description->isSearch => DraftOutcome::NotSearch,
            $description->housing !== Housing::Flat => DraftOutcome::OtherHousing,
            default => DraftOutcome::Understood,
        };

        if ($outcome !== DraftOutcome::Understood) {
            // Nothing was understood before - start again. Otherwise only the last message is of no use
            if ($isFirst) {
                $draft->clear();
            }

            return $outcome;
        }

        // The answer to "which city?" had no city in it: the bot asks again
        if ($draft->needsCity() && $description->cities === []) {
            return DraftOutcome::Understood;
        }

        $draft->update(['text' => $text, 'description' => $description, 'city_id' => $this->cityId($description)]);

        return DraftOutcome::Understood;
    }

    /**
     * Only when there is nothing to choose from: one city, and the bot searches in it.
     */
    private function cityId(Description $description): ?int
    {
        return count($description->cities) === 1
            ? City::searchable()->firstWhere('name', $description->cities[0])?->id
            : null;
    }
}
