<?php

namespace App\Places;

use App\Models\City;
use App\Models\Place;
use App\Models\PlaceAlias;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finds a place in the directory by a name as people and sites write it: the whole name,
 * then a part of it, then names that are only alike.
 */
final class FindPlaces
{
    /**
     * How much of a word must be the same. Chosen on the Russian names of 78 streets from real
     * listings: 76 are found by it, and the right one is always among them.
     */
    private const ALIKE = 0.75;

    /** As many as a person can choose from */
    private const MAX_ALIKE = 5;

    public function find(City $city, string $text): FoundPlaces
    {
        // A site adds the old name: "Толвінського(Леваневського) туп."
        preg_match('/\(([^)]+)\)/u', $text, $old);
        $names = array_filter(
            [PlaceName::of((string) preg_replace('/\([^)]*\)/u', ' ', $text)), PlaceName::of($old[1] ?? '')],
            fn (PlaceName $name) => $name->words !== [],
        );

        foreach ([$this->whole(...), $this->part(...)] as $search) {
            foreach ($names as $name) {
                $found = $this->ofSameKind($search($city, $name), $name);
                if ($found->isNotEmpty()) {
                    return new FoundPlaces($found, isSure: true);
                }
            }
        }

        $alike = collect($names)->flatMap(fn (PlaceName $name) => $this->alike($city, $name))->unique('id');

        return new FoundPlaces($alike->take(self::MAX_ALIKE)->values(), isSure: false);
    }

    /**
     * @return Collection<int, Place>
     */
    private function whole(City $city, PlaceName $name): Collection
    {
        return $this->places($city, fn (Builder $names) => $names->where('normalized', $name->normalized()));
    }

    /**
     * "Сахарова" is a word of "академіка сахарова", but "сад" is not of "садова".
     *
     * @return Collection<int, Place>
     */
    private function part(City $city, PlaceName $name): Collection
    {
        return $this->places($city, function (Builder $names) use ($name) {
            foreach ($name->words as $word) {
                $names->whereRaw("concat(' ', normalized, ' ') like ?", ["% {$word} %"]);
            }
        });
    }

    /**
     * A mistake or the other language: "Дерибасовская" for "Дерибасівська". The most alike go first.
     *
     * @return Collection<int, Place>
     */
    private function alike(City $city, PlaceName $name): Collection
    {
        $scores = [];
        foreach (PlaceAlias::whereRelation('place', 'city_id', $city->id)->toBase()->get(['place_id', 'normalized']) as $alias) {
            $score = $this->likeness($name->words, explode(' ', $alias->normalized));
            if ($score >= self::ALIKE) {
                $scores[$alias->place_id] = max($score, $scores[$alias->place_id] ?? 0);
            }
        }
        arsort($scores);

        return Place::findMany(array_keys($scores))
            ->sortBy(fn (Place $place) => array_search($place->id, array_keys($scores), true))
            ->values()
            ->toBase();
    }

    /**
     * Every word must have a pair, so the worst of them decides.
     *
     * @param  list<string>  $words
     * @param  list<string>  $others
     * @return float from 0 to 1
     */
    private function likeness(array $words, array $others): float
    {
        $worst = 1.0;
        foreach ($words as $word) {
            $best = 0.0;
            foreach ($others as $other) {
                $best = max($best, match (true) {
                    $word === $other => 1.0,
                    // "53" and "54" are alike as words, but they are two places
                    ctype_digit($word) || ctype_digit($other) => 0.0,
                    default => 1 - levenshtein($word, $other) / max(strlen($word), strlen($other)),
                });
            }
            $worst = min($worst, $best);
        }

        return $worst;
    }

    /**
     * @param  Closure(Builder<PlaceAlias>): mixed  $condition  for one of the names
     * @return Collection<int, Place>
     */
    private function places(City $city, Closure $condition): Collection
    {
        return $city->places()->whereHas('names', $condition)->orderBy('name')->orderBy('id')->get()->toBase();
    }

    /**
     * "вул. Нафтовиків" is not the lane with this name. But the kind may be wrong or have changed.
     *
     * @param  Collection<int, Place>  $places
     * @return Collection<int, Place>
     */
    private function ofSameKind(Collection $places, PlaceName $name): Collection
    {
        $sameKind = $places->filter(fn (Place $place) => PlaceName::of($place->name)->kind === $name->kind);

        return ($name->kind !== null && $sameKind->isNotEmpty() ? $sameKind : $places)->values();
    }
}
