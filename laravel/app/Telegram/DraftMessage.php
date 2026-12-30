<?php

namespace App\Telegram;

use App\Enums\DraftStep;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Models\SearchPlace;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\FindPlaces;
use App\Services\Places\PlaceName;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * What the bot says about a draft and which buttons it gives, at each step. Telegram HTML.
 */
final class DraftMessage
{
    /** Buttons under the question about the city. The rest of the cities can be written */
    public const CITIES = 6;

    public function __construct(
        private readonly SearchSummary $summary,
        private readonly SearchInShort $short,
    ) {}

    /**
     * @param  Search|null  $before  how it was before the last message, for a new search: it has nothing else to compare with
     */
    public function text(SearchDraft $draft, ?Search $before = null): string
    {
        return match ($draft->step()) {
            DraftStep::Describe => __('draft.ask', ['max' => SearchDraft::MAX_LENGTH]),
            DraftStep::Retry => __('draft.failed'),
            DraftStep::Change => $this->changeQuestion($draft),
            DraftStep::City => $this->cityQuestion($draft),
            DraftStep::Place => $this->placeQuestion($draft),
            DraftStep::Confirm => $this->understood($draft, $draft->search ?? $before),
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
            __('draft.city.choose'),
        ]);
    }

    /**
     * Cities the person has named, when the bot searches there, otherwise any of them.
     *
     * @return list<list<InlineKeyboardButton>>
     */
    private function cityRows(SearchDraft $draft): array
    {
        $all = City::searchable()->orderBy('name')->get();
        $named = $all->whereIn('name', $draft->description->cities ?? []);

        $rows = [];
        foreach (($named->isNotEmpty() ? $named : $all)->take(self::CITIES) as $city) {
            $rows[] = [new InlineKeyboardButton($city->name, callback_data: "draft:city:{$draft->id}:{$city->id}")];
        }

        return $rows;
    }

    private function placeQuestion(SearchDraft $draft): string
    {
        $place = $draft->unclearPlace();
        assert($place !== null && $draft->city !== null);

        $question = match (true) {
            $place->options === [] => 'unknown',
            $place->isAlike => 'alike',
            count($place->options) === FindPlaces::MAX_ALIKE => 'many',
            default => 'choose',
        };

        return __("draft.place.{$question}", [
            'mention' => e($place->mention),
            'city' => e($draft->city->name),
            'count' => count($place->options),
            'example' => e($this->fullName($place)),
        ]);
    }

    /**
     * How to write one of the places so that it is the only one: "21 Жемчужина" or the name itself.
     */
    private function fullName(MentionedPlace $place): string
    {
        $words = PlaceName::of(implode(' ', $place->options))->words;
        $number = array_find($words, fn (string $word) => ctype_digit($word));

        return $number === null ? (string) collect($place->options)->first() : "{$number} {$place->mention}";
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

    private function understood(SearchDraft $draft, ?Search $was): string
    {
        $description = $draft->description;
        $search = $draft->asSearch();
        assert($description !== null && $search !== null);

        return collect([
            // The message with the old values is deleted, so this one says what is different
            $was === null ? null : $this->short->changes($was, $search),
            '<b>'.__('draft.understood').'</b>',
            $this->summary->details($search),
            $this->wholeCity($search),
            $this->howToDropPart($search),
            $description->unclear !== [] ? __('draft.unclear', ['what' => e(implode('; ', $description->unclear))]) : null,
            __('draft.confirm'),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * That the bot looks everywhere, when no place limits the search. "Крім Аркадії" does.
     */
    private function wholeCity(Search $search): ?string
    {
        $wanted = $search->places->where('wanted', true);

        return match (true) {
            $search->places->isEmpty() => (string) __('draft.whole_city'),
            $wanted->isNotEmpty() && $wanted->every(fn (SearchPlace $place) => ! $place->isFound()) => (string) __('draft.whole_city_unknown'),
            default => null,
        };
    }

    /**
     * The model has never heard of the parts from the person: "прибери Чорну Гору" changes nothing for it, and
     * "крім" always works.
     */
    private function howToDropPart(Search $search): ?string
    {
        $part = $search->places->where('wanted', true)
            ->flatMap(fn (SearchPlace $place) => $this->summary->partsOf($place, $search))->last();

        return $part === null ? null : (string) __('draft.drop_part', ['part' => e($part)]);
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
