<?php

namespace App\Telegram;

use App\Enums\EuroTwoRoomChoice;
use App\Models\Place;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\SearchPlace;
use App\Services\Places\DistrictParts;
use App\Services\Places\PlaceName;
use App\Services\Places\Whereabouts;
use Illuminate\Support\Collection;

/**
 * The conditions of a search in words, Telegram HTML. A condition that is not set is named too:
 * the person sees that the bot does not limit it.
 */
final class SearchSummary
{
    public function __construct(
        private readonly Whereabouts $whereabouts,
        private readonly DistrictParts $parts,
    ) {}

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
     *
     * @param  bool  $withParts  whether to say what a district includes
     */
    public function details(Search $search, bool $withParts = true): string
    {
        [$required, $optional] = $search->wishes->partition(fn (SearchCriterion $wish) => $wish->required);

        return collect([
            implode("\n", $this->conditions($search)),
            $this->wishes(__('search.required'), $required),
            $this->wishes(__('search.optional'), $optional),
            $this->places($search, $withParts),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * The same without markup: the model reads it in place of a description when the person has not written one.
     * What a district includes is not there: the person has not named it.
     */
    public function plain(Search $search): string
    {
        return html_entity_decode(strip_tags($this->details($search, withParts: false)));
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

    private function places(Search $search, bool $withParts): ?string
    {
        if ($search->places->isEmpty()) {
            return null;
        }

        $lines = $search->places->map(function (SearchPlace $place) use ($search, $withParts) {
            $parts = $withParts ? $this->partsOf($place, $search) : collect();
            $name = $this->placeName($place)
                .($parts->isEmpty() ? '' : __('search.places.with_parts', ['parts' => e($parts->implode(', '))]));
            $line = $place->wanted ? $name : __('search.places.except', ['place' => $name]);

            return '• '.($place->isFound() ? $line : __('search.places.skipped', ['place' => $line]));
        });

        return '<b>'.__('search.places.title')."</b>\n{$lines->implode("\n")}";
    }

    /**
     * The names of the districts inside this one, without those the person does not want.
     *
     * @return Collection<int, string>
     */
    public function partsOf(SearchPlace $place, Search $search): Collection
    {
        if ($place->place === null || $place->reach() !== null) {
            return collect();
        }

        $unwanted = $place->wanted ? $search->places->where('wanted', false)->pluck('place_id') : collect();

        return $this->parts->of($place->place)->reject(fn (Place $part) => $unwanted->contains($part->id))->map(fn (Place $part) => $part->name)->values();
    }

    /**
     * "Селище Котовського (Поскот)", "Парк Перемоги, до 1 км навколо". Telegram HTML.
     */
    public function placeName(SearchPlace $place): string
    {
        $name = e(match (true) {
            $place->place === null => $place->mention.($place->within !== null ? " ({$place->within})" : ''),
            // "Черняховського" is "вулиця Артура Савельєва" now, and the person may not know it
            array_diff(PlaceName::of($place->mention)->words, PlaceName::of($place->place->name)->words) !== [] => "{$place->place->name} ({$place->mention})",
            default => $place->place->name,
        });
        if (! $place->isFound() || $place->reach() === null) {
            return $name;
        }

        $isMeasured = $place->shape !== null || ($place->place !== null && $this->whereabouts->of($place->place) !== null);

        return $isMeasured
            ? __('search.places.near', ['place' => $name, 'distance' => $this->distance($place->reach())])
            : __('search.places.not_measured', ['place' => $name]);
    }

    /**
     * "500 м", "1,5 км"
     */
    private function distance(int $metres): string
    {
        return $metres < 1000
            ? __('search.places.metres', ['count' => $metres])
            : __('search.places.kilometres', ['count' => str_replace('.', ',', (string) round($metres / 1000, 1))]);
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
