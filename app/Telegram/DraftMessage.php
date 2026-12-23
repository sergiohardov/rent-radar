<?php

namespace App\Telegram;

use App\Descriptions\Description;
use App\Descriptions\MentionedPlace;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchDraft;
use Illuminate\Database\Eloquent\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * What the bot says about a draft and which buttons it gives, by what the draft still lacks. Telegram HTML.
 */
final class DraftMessage
{
    public function __construct(
        private readonly SearchSummary $summary,
    ) {}

    public function text(SearchDraft $draft): string
    {
        return match (true) {
            $draft->needsText() => __('draft.ask', ['max' => SearchDraft::MAX_LENGTH]),
            $draft->description === null && $draft->search !== null => $this->changeQuestion($draft->search),
            $draft->description === null => __('draft.failed'),
            $draft->city === null => $this->cityQuestion($draft->description),
            default => $this->understood($draft->description, $draft->city),
        };
    }

    public function buttons(SearchDraft $draft): InlineKeyboardMarkup
    {
        $markup = new InlineKeyboardMarkup;

        if ($draft->needsText() || ($draft->description === null && ! $draft->isBlank())) {
            return $markup->addRow($this->button('cancel', $draft));
        }

        if ($draft->isComplete()) {
            return $markup->addRow(
                new InlineKeyboardButton(__('draft.buttons.confirm'), callback_data: "draft:confirm:{$draft->id}:{$draft->version()}"),
                $this->button('cancel', $draft),
            );
        }

        if ($draft->description === null) {
            $markup->addRow($this->button('retry', $draft));
        } else {
            foreach ($this->citiesToChoose($draft->description) as $city) {
                $markup->addRow(new InlineKeyboardButton($city->name, callback_data: "draft:city:{$draft->id}:{$city->id}"));
            }
        }

        return $markup->addRow($this->button('rewrite', $draft), $this->button('cancel', $draft));
    }

    private function changeQuestion(Search $search): string
    {
        return implode("\n\n", ['<b>'.__('draft.change.now').'</b>', $this->summary->details($search), __('draft.change.ask')]);
    }

    private function cityQuestion(Description $description): string
    {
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
     * Those the person has named, when the bot searches there, otherwise all of them.
     *
     * @return Collection<int, City>
     */
    private function citiesToChoose(Description $description): Collection
    {
        $all = City::searchable()->orderBy('name')->get();
        $named = $all->whereIn('name', $description->cities);

        return $named->isNotEmpty() ? $named : $all;
    }

    private function understood(Description $description, City $city): string
    {
        return collect([
            '<b>'.__('draft.understood').'</b>',
            $this->summary->details($description->search($city)),
            $this->places($description),
            $description->unclear !== [] ? __('draft.unclear', ['what' => e(implode('; ', $description->unclear))]) : null,
            __('draft.confirm'),
        ])
            ->filter()
            ->implode("\n\n");
    }

    private function places(Description $description): ?string
    {
        if ($description->places === []) {
            return null;
        }

        $lines = array_map(function (MentionedPlace $place) {
            $name = e($place->mention).($place->within !== null ? ' ('.e($place->within).')' : '');

            return '• '.($place->wanted ? $name : __('draft.places.except', ['place' => $name]));
        }, $description->places);

        return '<b>'.__('draft.places.title')."</b>\n".implode("\n", $lines)."\n\n".__('draft.places.not_yet');
    }

    /**
     * @param  string  $action  a key in lang/uk/draft.php and a route in routes/telegram.php
     */
    private function button(string $action, SearchDraft $draft): InlineKeyboardButton
    {
        return new InlineKeyboardButton(__("draft.buttons.{$action}"), callback_data: "draft:{$action}:{$draft->id}");
    }
}
