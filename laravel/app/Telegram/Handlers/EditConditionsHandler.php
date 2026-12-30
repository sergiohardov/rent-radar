<?php

namespace App\Telegram\Handlers;

use App\Enums\EditScreen;
use App\Models\City;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
use App\Telegram\ConditionsPanel;
use App\Telegram\PressedMessage;
use App\Telegram\SearchSummary;
use Closure;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;

/**
 * Changes the conditions of a draft by buttons. The model is not asked, so this works when it is down or
 * the person has no tries left. It is one message that changes with every press: a condition opens its
 * values, and a value goes back to the conditions. Only the floor stays open, as its values add up.
 */
class EditConditionsHandler
{
    public function __construct(
        private readonly DraftHandler $drafts,
        private readonly ConditionsPanel $panel,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * All the conditions.
     */
    public function __invoke(Nutgram $bot, string $id): void
    {
        $this->show($bot, $this->drafts->pressed($bot, $id), EditScreen::Conditions);
    }

    /**
     * The values of one of them.
     */
    public function open(Nutgram $bot, string $id, string $screen): void
    {
        $this->show($bot, $this->drafts->pressed($bot, $id), EditScreen::tryFrom($screen) ?? EditScreen::Conditions);
    }

    public function rooms(Nutgram $bot, string $id, string $rooms): void
    {
        $this->put($bot, $id, fn (Description $current) => $this->panel->withRooms($current, $rooms));
    }

    public function price(Nutgram $bot, string $id, string $price): void
    {
        $this->put($bot, $id, fn (Description $current) => $this->panel->withPrice($current, $price));
    }

    public function floor(Nutgram $bot, string $id, string $floor): void
    {
        $this->put(
            $bot, $id, fn (Description $current) => $this->panel->withFloor($current, $floor),
            then: $floor === ConditionsPanel::NO_LIMIT ? EditScreen::Conditions : EditScreen::Floor,
        );
    }

    public function area(Nutgram $bot, string $id, string $area): void
    {
        $this->put($bot, $id, fn (Description $current) => $this->panel->withArea($current, $area));
    }

    /**
     * The places stay in the city they are in.
     */
    public function city(Nutgram $bot, string $id, string $cityId): void
    {
        $city = City::searchable()->find($cityId);

        $this->change($bot, $id, function (SearchDraft $draft, Description $was) use ($city) {
            if ($city === null || $city->id === $draft->city_id) {
                return;
            }

            $now = $was->inCity($city);
            $before = $this->words($draft, $was);
            $draft->city()->associate($city);
            $draft->edit($now, $before, [...$this->words($draft, $now), ...$this->removedPlaces($was, $now)]);
        });
    }

    /**
     * @param  string  $version  of the draft under which the button was: the numbers were others there
     */
    public function dropPlace(Nutgram $bot, string $id, string $version, string $number): void
    {
        $this->change($bot, $id, function (SearchDraft $draft, Description $was) use ($version, $number) {
            $now = $was->withoutPlace((int) $number);

            if ($draft->version() === $version && $now->places !== $was->places) {
                $draft->edit($now, [], $this->removedPlaces($was, $now));
            }
        });
    }

    /**
     * Changes a condition that is a column of the search.
     *
     * @param  Closure(Description): Description  $with  gives the same conditions when there is nothing to change
     * @param  EditScreen  $then  what to show after it
     */
    private function put(Nutgram $bot, string $id, Closure $with, EditScreen $then = EditScreen::Conditions): void
    {
        $this->change($bot, $id, function (SearchDraft $draft, Description $was) use ($with) {
            $now = $with($was);

            if ($now->conditions() !== $was->conditions()) {
                $draft->edit($now, $this->words($draft, $was), $this->words($draft, $now));
            }
        }, $then);
    }

    /**
     * @param  Closure(SearchDraft, Description): void  $change  gets the draft and its present conditions
     */
    private function change(Nutgram $bot, string $id, Closure $change, EditScreen $then = EditScreen::Conditions): void
    {
        $draft = $this->drafts->pressed($bot, $id);

        DB::transaction(function () use ($draft, $change) {
            // Two quick presses come at the same time: the second one waits here for the first
            $draft = SearchDraft::lockForUpdate()->find($draft->id);
            if ($draft === null || ! $draft->canBeEdited()) {
                return;
            }

            $was = $draft->current();
            assert($was !== null);
            $change($draft, $was);
        });

        $draft = $draft->fresh();
        // Canceled or saved by a press at the same time, that one has already changed the message
        if ($draft !== null) {
            $this->show($bot, $draft, $then);
        }
    }

    private function show(Nutgram $bot, SearchDraft $draft, EditScreen $screen): void
    {
        // Under an old message: say, the bot has asked for the city since then
        if (! $draft->canBeEdited()) {
            $this->drafts->show($bot, $draft);

            return;
        }

        // Cards wait while the person is busy with the search, see User::isBusyWithSearch()
        $draft->touch();
        PressedMessage::edit($bot, $this->panel->text($draft, $screen), $this->panel->buttons($draft, $screen));
    }

    /**
     * What the text of the search says about the places that have gone. The model reads all of it at the next
     * correction in words, and "Аркадія" at its beginning would come back.
     *
     * @return array<string, string>
     */
    private function removedPlaces(Description $was, Description $now): array
    {
        $gone = array_filter($was->places, fn (MentionedPlace $place) => ! in_array($place, $now->places, true));

        return $gone === [] ? [] : ['places' => __('conditions.places.removed', [
            'places' => implode(', ', array_map(fn (MentionedPlace $place) => "«{$place->mention}»", $gone)),
        ])];
    }

    /**
     * @return array<string, string>
     */
    private function words(SearchDraft $draft, Description $description): array
    {
        assert($draft->city !== null);

        return $this->summary->conditions($description->search($draft->city));
    }
}
