<?php

namespace App\Telegram\Handlers;

use App\Enums\EditTab;
use App\Models\City;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
use App\Telegram\EditPanel;
use App\Telegram\PressedMessage;
use App\Telegram\SearchSummary;
use Closure;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;

/**
 * Changes the conditions of a draft by buttons. The model is not asked, so this works when it
 * is down or the person has no tries left. All of it is one message that changes with every
 * press. "Save" under it is the same "confirm" as after a correction in words.
 */
class EditDraftHandler
{
    public function __construct(
        private readonly DraftHandler $drafts,
        private readonly EditPanel $panel,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * The button "change by hand" and the first tab.
     */
    public function __invoke(Nutgram $bot, string $id): void
    {
        $this->show($bot, $this->drafts->pressed($bot, $id), EditTab::RoomsAndPrice);
    }

    public function floorAndArea(Nutgram $bot, string $id): void
    {
        $this->show($bot, $this->drafts->pressed($bot, $id), EditTab::FloorAndArea);
    }

    public function rooms(Nutgram $bot, string $id, string $rooms): void
    {
        $this->change($bot, $id, EditTab::RoomsAndPrice, fn (Description $current) => $this->panel->withRooms($current, $rooms));
    }

    public function price(Nutgram $bot, string $id, string $price): void
    {
        $this->change($bot, $id, EditTab::RoomsAndPrice, fn (Description $current) => $this->panel->withPrice($current, $price));
    }

    public function floor(Nutgram $bot, string $id, string $floor): void
    {
        $this->change($bot, $id, EditTab::FloorAndArea, fn (Description $current) => $this->panel->withFloor($current, $floor));
    }

    public function area(Nutgram $bot, string $id, string $area): void
    {
        $this->change($bot, $id, EditTab::FloorAndArea, fn (Description $current) => $this->panel->withArea($current, $area));
    }

    public function city(Nutgram $bot, string $id): void
    {
        $this->show($bot, $this->drafts->pressed($bot, $id), EditTab::City);
    }

    public function toCity(Nutgram $bot, string $id, string $cityId): void
    {
        $draft = $this->drafts->pressed($bot, $id);
        $city = City::searchable()->find($cityId);
        $was = $draft->current();

        if ($city !== null && $was !== null && $draft->canBeEdited() && $city->id !== $draft->city_id) {
            $now = $was->inCity($city);
            $before = $this->words($draft, $was);
            $draft->city()->associate($city);
            $draft->edit($now, $before, $this->words($draft, $now));
        }

        $this->show($bot, $draft, EditTab::City);
    }

    /**
     * @param  Closure(Description): Description  $change  gives the same conditions when there is nothing to change
     */
    private function change(Nutgram $bot, string $id, EditTab $tab, Closure $change): void
    {
        $draft = $this->drafts->pressed($bot, $id);

        DB::transaction(function () use ($draft, $change) {
            // Quick presses of "+500" come at the same time: each waits here for the one before
            $draft = SearchDraft::lockForUpdate()->find($draft->id);
            if ($draft === null || ! $draft->canBeEdited()) {
                return;
            }

            $was = $draft->current();
            assert($was !== null);
            $now = $change($was);

            if ($now->conditions() !== $was->conditions()) {
                $draft->edit($now, $this->words($draft, $was), $this->words($draft, $now));
            }
        });

        $draft = $draft->fresh();
        // Canceled or saved by a press at the same time, that one has already changed the message
        if ($draft !== null) {
            $this->show($bot, $draft, $tab);
        }
    }

    private function show(Nutgram $bot, SearchDraft $draft, EditTab $tab): void
    {
        // Under an old message: say, the bot has asked for the city since then
        if (! $draft->canBeEdited()) {
            $this->drafts->show($bot, $draft);

            return;
        }

        // Cards wait while the person is busy with the search, see User::isBusyWithSearch()
        $draft->touch();
        PressedMessage::edit($bot, $this->panel->text($draft, $tab), $this->panel->buttons($draft, $tab));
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
