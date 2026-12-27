<?php

namespace App\Services\Descriptions;

use App\Contracts\DescriptionReader;
use App\Enums\DraftOutcome;
use App\Enums\DraftStep;
use App\Enums\Housing;
use App\Exceptions\ModelFailed;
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
        private readonly ReadingLimits $limits,
        private readonly SettlePlaces $places,
    ) {}

    /**
     * @param  string  $message  the description, the city or a correction, by the step of the draft
     */
    public function read(SearchDraft $draft, string $message): DraftOutcome
    {
        // A second press or message while the model thinks would be paid twice
        $lock = Cache::lock("read-draft:{$draft->id}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            return DraftOutcome::Busy;
        }

        try {
            return $this->understand($draft, $draft->textWith($message));
        } catch (ModelFailed $e) {
            report($e);

            return DraftOutcome::Failed;
        } finally {
            $lock->release();
        }
    }

    private function understand(SearchDraft $draft, string $text): DraftOutcome
    {
        $step = $draft->step();

        $refusal = $this->limits->refusal($draft->user);
        if ($refusal === DraftOutcome::OffTopic) {
            return $refusal;
        }

        // If the model does not read it now, the person does not write everything again
        if ($step->isFirst()) {
            $draft->update(['text' => $text]);
        }
        if ($refusal !== null) {
            return $refusal;
        }

        $description = $this->reader->read($text, $draft->user, current: $draft->current());

        if (SearchDraft::whereKey($draft->id)->doesntExist()) {
            return DraftOutcome::Gone;
        }

        $outcome = match (true) {
            ! $description->isSearch => DraftOutcome::NotSearch,
            // All the text is still about a flat, but "how are you?" at its end must not stay in it
            ! $step->isFirst() && ! $description->lastLineCounts => DraftOutcome::NotSearch,
            $description->housing !== Housing::Flat => DraftOutcome::OtherHousing,
            default => DraftOutcome::Understood,
        };

        $outcome === DraftOutcome::NotSearch
            ? $this->limits->countOffTopic($draft->user)
            : $this->limits->forgetOffTopic($draft->user);

        if ($outcome !== DraftOutcome::Understood) {
            // Nothing was understood before - start again. Otherwise only the last message is of no use
            if ($step->isFirst()) {
                $draft->startOver();
            }

            return $outcome;
        }

        // The answer to "which city?" had no city in it: the bot asks again
        if ($step === DraftStep::City && $description->cities === []) {
            return DraftOutcome::Understood;
        }

        if ($description->cities === [] && ! $step->isFirst() && ($chosen = $draft->city ?? $draft->search?->city)) {
            $description = $description->inCity($chosen)->withPlaces($description->places);
        }
        $city = $this->city($description);
        if ($city !== null) {
            $description = $this->places->settle($description, $city, $city->id === $draft->city_id ? $draft->current() : null);
        }

        $draft->update(['text' => $text, 'description' => $description, 'city_id' => $city?->id]);
        $draft->setRelation('city', $city);

        return DraftOutcome::Understood;
    }

    /**
     * Only when there is nothing to choose from: one city, and the bot searches in it.
     */
    private function city(Description $description): ?City
    {
        return count($description->cities) === 1
            ? City::searchable()->firstWhere('name', $description->cities[0])
            : null;
    }
}
