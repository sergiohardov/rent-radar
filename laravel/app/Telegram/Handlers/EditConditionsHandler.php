<?php

namespace App\Telegram\Handlers;

use App\Enums\EditScreen;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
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
        $this->change($bot, $id, fn (Description $current) => $this->panel->withRooms($current, $rooms));
    }

    public function price(Nutgram $bot, string $id, string $price): void
    {
        $this->change($bot, $id, fn (Description $current) => $this->panel->withPrice($current, $price));
    }

    public function floor(Nutgram $bot, string $id, string $floor): void
    {
        $this->change(
            $bot, $id, fn (Description $current) => $this->panel->withFloor($current, $floor),
            then: $floor === ConditionsPanel::NO_LIMIT ? EditScreen::Conditions : EditScreen::Floor,
        );
    }

    public function area(Nutgram $bot, string $id, string $area): void
    {
        $this->change($bot, $id, fn (Description $current) => $this->panel->withArea($current, $area));
    }

    /**
     * @param  Closure(Description): Description  $change  gives the same conditions when there is nothing to change
     * @param  EditScreen  $then  what to show after it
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
            $now = $change($was);

            if ($now->conditions() !== $was->conditions()) {
                $draft->edit($now, $this->words($draft, $was), $this->words($draft, $now));
            }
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
     * @return array<string, string>
     */
    private function words(SearchDraft $draft, Description $description): array
    {
        assert($draft->city !== null);

        return $this->summary->conditions($description->search($draft->city));
    }
}
