<?php

namespace App\Telegram;

use App\Descriptions\DraftStep;
use App\Models\City;
use App\Models\SearchDraft;
use App\Places\PlaceKind;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * What the bot says about a draft and which buttons it gives, at each step. Telegram HTML.
 */
final class DraftMessage
{
    public function __construct(
        private readonly SearchSummary $summary,
    ) {}

    public function text(SearchDraft $draft): string
    {
        return match ($draft->step()) {
            DraftStep::Describe => __('draft.ask', ['max' => SearchDraft::MAX_LENGTH]),
            DraftStep::Retry => __('draft.failed'),
            DraftStep::Change => $this->changeQuestion($draft),
            DraftStep::City => $this->cityQuestion($draft),
            DraftStep::Place => $this->placeQuestion($draft),
            DraftStep::Confirm => $this->understood($draft),
        };
    }

    public function buttons(SearchDraft $draft): InlineKeyboardMarkup
    {
        $cancel = $this->button('cancel', $draft);
        $rewrite = $this->button('rewrite', $draft);

        $rows = match ($draft->step()) {
            DraftStep::Describe => [[$cancel]],
            DraftStep::Change => [[$this->button('edit', $draft)], [$cancel]],
            DraftStep::Retry => [[$this->button('retry', $draft)], [$rewrite, $cancel]],
            DraftStep::City => [...$this->cityRows($draft), [$rewrite, $cancel]],
            DraftStep::Place => [
                ...$this->placeRows($draft),
                // Of several places with this name the person chooses, there is nothing to add. Nor to a block
                ...($draft->unclearPlace()?->isKnown() || $draft->unclearPlace()?->kind->isInDirectory() === false ? [] : [[$this->button('ask-place', $draft, $draft->version())]]),
                [$this->button('no-place', $draft, $draft->version())],
                [$cancel],
            ],
            DraftStep::Confirm => [[$this->button('confirm', $draft, $draft->version()), $cancel], [$this->button('edit', $draft)]],
        };

        return array_reduce($rows, fn (InlineKeyboardMarkup $markup, array $row) => $markup->addRow(...$row), new InlineKeyboardMarkup);
    }

    private function changeQuestion(SearchDraft $draft): string
    {
        assert($draft->search !== null);

        return implode("\n\n", ['<b>'.__('draft.change.now').'</b>', $this->summary->details($draft->search), __('draft.change.ask')]);
    }

    private function cityQuestion(SearchDraft $draft): string
    {
        $description = $draft->description;
        assert($description !== null);
        $named = e(implode(', ', $description->cities));

        return implode("\n\n", [
            match (count($description->cities)) {
                0 => __('draft.city.none'),
                1 => __('draft.city.unknown', ['city' => $named]),
                default => __('draft.city.several', ['cities' => $named]),
            },
            __('draft.city.known', ['cities' => e(City::searchable()->orderBy('name')->pluck('name')->implode(', '))]),
        ]);
    }

    /**
     * Cities the person has named, when the bot searches there, otherwise all of them.
     *
     * @return list<list<InlineKeyboardButton>>
     */
    private function cityRows(SearchDraft $draft): array
    {
        $all = City::searchable()->orderBy('name')->get();
        $named = $all->whereIn('name', $draft->description->cities ?? []);

        $rows = [];
        foreach ($named->isNotEmpty() ? $named : $all as $city) {
            $rows[] = [new InlineKeyboardButton($city->name, callback_data: "draft:city:{$draft->id}:{$city->id}")];
        }

        return $rows;
    }

    private function placeQuestion(SearchDraft $draft): string
    {
        $place = $draft->unclearPlace();
        assert($place !== null && $draft->city !== null);

        $question = match (true) {
            $place->kind === PlaceKind::Block => 'no_block',
            $place->options === [] => 'unknown',
            $place->isAlike => 'alike',
            default => 'choose',
        };

        return __("draft.place.{$question}", [
            'mention' => e($place->mention),
            'city' => e($draft->city->name),
        ]);
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function placeRows(SearchDraft $draft): array
    {
        $rows = [];
        foreach ($draft->unclearPlace()->options ?? [] as $id => $name) {
            $rows[] = [new InlineKeyboardButton($name, callback_data: "draft:place:{$draft->id}:{$id}")];
        }

        return $rows;
    }

    private function understood(SearchDraft $draft): string
    {
        $description = $draft->description;
        assert($description !== null && $draft->city !== null);

        return collect([
            '<b>'.__('draft.understood').'</b>',
            $this->summary->details($description->search($draft->city)),
            $description->unclear !== [] ? __('draft.unclear', ['what' => e(implode('; ', $description->unclear))]) : null,
            __('draft.confirm'),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * @param  string  $action  a key in lang/uk/draft.php and a route in routes/telegram.php
     * @param  string  ...$parameters  what the route takes after the id
     */
    public function button(string $action, SearchDraft $draft, string ...$parameters): InlineKeyboardButton
    {
        return new InlineKeyboardButton(
            __("draft.buttons.{$action}"),
            callback_data: implode(':', ['draft', $action, $draft->id, ...$parameters]),
        );
    }
}
