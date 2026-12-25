<?php

namespace App\Telegram;

use App\Matching\EuroTwoRoomChoice;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchPlace;
use App\Places\PlaceKind;
use App\Places\PlaceName;
use Illuminate\Support\Collection;

/**
 * The conditions of a search in words, Telegram HTML. A condition that is not set is named too:
 * the person sees that the bot does not limit it.
 */
final class SearchSummary
{
    public function text(Search $search): string
    {
        return implode("\n\n", [
            '<b>'.__($search->isPaused() ? 'search.paused' : 'search.active').'</b>',
            $this->details($search),
            __('search.unknown'),
        ]);
    }

    /**
     * Only the conditions, the wishes and the places, also of a search that is not saved yet.
     */
    public function details(Search $search): string
    {
        [$required, $optional] = $search->wishes->partition(fn (SearchCriterion $wish) => $wish->required);

        return collect([
            implode("\n", $this->conditions($search)),
            $this->wishes(__('search.required'), $required),
            $this->wishes(__('search.optional'), $optional),
            $this->places($search),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * The same without markup: the model reads it in place of a description when the person has not written one.
     */
    public function plain(Search $search): string
    {
        return html_entity_decode(strip_tags($this->details($search)));
    }

    /**
     * A line for every condition.
     *
     * @return array<string, string>
     */
    public function conditions(Search $search): array
    {
        $price = $search->price_max !== null
            ? number_format($search->price_max, thousands_separator: ' ').' '.$search->price_currency->sign()
            : null;

        return [
            'city' => __('search.city', ['city' => e($search->city->name)]),
            'rooms' => $this->limits('rooms', $search->rooms_min, $search->rooms_max)
                .($search->euro_two_room === EuroTwoRoomChoice::Reject ? __('search.no_euro_two_room') : ''),
            'price' => $this->limits('price', null, $price),
            'floor' => $this->limits('floor', $search->floor_min, $search->floor_max)
                .($search->not_last_floor ? __('search.not_last_floor') : ''),
            'area' => $this->limits('area', $search->area_min, $search->area_max),
        ];
    }

    private function places(Search $search): ?string
    {
        if ($search->places->isEmpty()) {
            return null;
        }

        $lines = $search->places->map(function (SearchPlace $place) {
            $name = e(match (true) {
                $place->place === null => $place->mention.($place->within !== null ? " ({$place->within})" : ''),
                // "Черняховського" is "вулиця Артура Савельєва" now, and the person may not know it
                array_diff(PlaceName::of($place->mention)->words, PlaceName::of($place->place->name)->words) !== [] => "{$place->place->name} ({$place->mention})",
                default => $place->place->name,
            });

            return '• '.match (true) {
                ! $place->wanted => __('search.places.except', ['place' => $name]),
                $place->kind === PlaceKind::Street && $place->place === null => __('search.places.unknown', ['place' => $name]),
                default => $name,
            };
        });

        // What the bot does not take into account, see StreetFilter
        $isWholeCity = $search->places->contains(fn (SearchPlace $place) => $place->wanted && $place->kind !== PlaceKind::Street);

        return collect([
            '<b>'.__('search.places.title')."</b>\n{$lines->implode("\n")}",
            $isWholeCity ? __('search.places.whole_city') : null,
            $search->places->contains(fn (SearchPlace $place) => ! $place->wanted) ? __('search.places.except_not_yet') : null,
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * @param  string  $condition  a key in lang/uk/search.php with a text for every case
     */
    private function limits(string $condition, ?int $min, int|string|null $max): string
    {
        $case = match (true) {
            $min === null && $max === null => 'any',
            $min === null => 'max',
            $max === null => 'min',
            $min === $max => 'exact',
            default => 'between',
        };

        return __("search.{$condition}.{$case}", ['min' => $min, 'max' => $max]);
    }

    /**
     * @param  Collection<int, SearchCriterion>  $wishes
     */
    private function wishes(string $title, Collection $wishes): ?string
    {
        if ($wishes->isEmpty()) {
            return null;
        }

        return "<b>{$title}</b>\n".$wishes->map(fn (SearchCriterion $wish) => '• '.e($wish->wish))->implode("\n");
    }
}
