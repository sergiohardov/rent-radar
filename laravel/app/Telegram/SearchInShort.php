<?php

namespace App\Telegram;

use App\Enums\Currency;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchPlace;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A search in as few words as a button takes, and what differs between two of them. All of it, with
 * the conditions the person has not set, is in SearchSummary.
 */
final class SearchInShort
{
    public function __construct(
        private readonly SearchSummary $summary,
    ) {}

    /**
     * @return array{rooms: string, price: string, floor: string, area: string} by the same keys as in SearchSummary
     */
    public function conditions(Search $search): array
    {
        return [
            'rooms' => $this->range('rooms', $search->rooms_min, $search->rooms_max),
            'price' => $search->price_max === null
                ? __('conditions.price.any')
                : __('conditions.price.max', ['price' => $this->money($search->price_max, $search->price_currency)]),
            'floor' => __('conditions.floor.label', ['floor' => $this->floor($search)]),
            'area' => $this->range('area', $search->area_min, $search->area_max),
        ];
    }

    /**
     * "до 9, не перший, не останній"
     */
    public function floor(Search $search): string
    {
        // "Not the first" is from the second one, and people say the former
        $isNotFirst = $search->floor_min === 2 && $search->floor_max !== 2;
        $min = $isNotFirst ? null : $search->floor_min;

        return collect([
            $min !== null || $search->floor_max !== null ? $this->range('floor', $min, $search->floor_max) : null,
            $isNotFirst ? __('conditions.floor.not_first') : null,
            $search->not_last_floor ? __('conditions.floor.not_last') : null,
        ])->filter()->implode(', ') ?: __('conditions.floor.any');
    }

    /**
     * Without markup: a button takes none.
     *
     * @return list<string> in the order of the search
     */
    public function placeNames(Search $search): array
    {
        return array_values($search->places->map(function (SearchPlace $place) {
            $name = html_entity_decode($this->summary->placeName($place), ENT_QUOTES);

            return $place->wanted ? $name : __('conditions.places.except', ['place' => $name]);
        })->all());
    }

    /**
     * @param  list<string>  $names
     */
    public function places(array $names): string
    {
        return __('conditions.places.label', ['places' => $names === [] ? __('conditions.places.any') : implode(', ', $names)]);
    }

    public function importance(bool $required): string
    {
        return __('conditions.wishes.importance.'.($required ? 'required' : 'optional'));
    }

    public function money(int $amount, Currency $currency): string
    {
        return "{$this->number($amount)} {$currency->sign()}";
    }

    public function number(int $value): string
    {
        return number_format($value, thousands_separator: ' ');
    }

    /**
     * "• Ціна: до 15 000 грн → до 18 000 грн" under a title. Telegram HTML.
     *
     * @return string|null null when nothing has changed
     */
    public function changes(Search $was, Search $now): ?string
    {
        $changes = [...$this->conditionChanges($was, $now), ...$this->placeChanges($was, $now), ...$this->wishChanges($was, $now)];

        return $changes === [] ? null : '<b>'.__('conditions.changes')."</b>\n".implode("\n", $changes);
    }

    /**
     * @return list<string>
     */
    private function conditionChanges(Search $was, Search $now): array
    {
        [$old, $new] = [$this->summary->conditions($was), $this->summary->conditions($now)];
        [$oldInShort, $newInShort] = [$this->conditions($was), $this->conditions($now)];

        $changes = [];
        foreach (array_diff_assoc($new, $old) as $condition => $line) {
            $isInShort = ($oldInShort[$condition] ?? null) !== ($newInShort[$condition] ?? null);
            // The same words as on the button. "Without euro two-room flats" is only in the summary
            [$from, $to] = $isInShort ? [$oldInShort[$condition], $newInShort[$condition]] : [$old[$condition], $line];

            $changes[] = "• {$from} → ".Str::after($to, ': ');
        }

        return $changes;
    }

    /**
     * @return list<string>
     */
    private function placeChanges(Search $was, Search $now): array
    {
        [$old, $new] = [$this->placeNames($was), $this->placeNames($now)];

        // The names came from the person
        return $old === $new ? [] : [e('• '.$this->places($old).' → '.Str::after($this->places($new), ': '))];
    }

    /**
     * "• Можна з котом: обов'язково → бажано", "• Є балкон: додано, бажано", "• Є ліфт: прибрано".
     *
     * @return list<string>
     */
    private function wishChanges(Search $was, Search $now): array
    {
        // The other answer to the same question is another wish: without furniture, not with it
        $byMeaning = fn (Search $search): Collection => $search->wishes->toBase()
            ->keyBy(fn (SearchCriterion $wish) => Str::lower($wish->criterion->question).$wish->expected->value);
        [$old, $new] = [$byMeaning($was), $byMeaning($now)];

        $changes = [];
        foreach ($old->union($new) as $meaning => $wish) {
            [$before, $after] = [$old->get($meaning)?->required, $new->get($meaning)?->required];
            if ($before === $after) {
                continue;
            }

            $changes[] = '• '.__('conditions.wishes.changes.'.match (true) {
                $before === null => 'added',
                $after === null => 'removed',
                default => 'importance',
            }, [
                'wish' => e($wish->wish),
                'was' => $before === null ? '' : $this->importance($before),
                'now' => $after === null ? '' : $this->importance($after),
            ]);
        }

        return $changes;
    }

    /**
     * @param  string  $condition  a key in lang/uk/conditions.php with a text for every case
     */
    private function range(string $condition, ?int $min, ?int $max): string
    {
        return __("conditions.{$condition}.".match (true) {
            $min === null && $max === null => 'any',
            $min === null => 'max',
            $max === null => 'min',
            $min === $max => 'exact',
            default => 'between',
        }, ['min' => $min, 'max' => $max]);
    }
}
