<?php

namespace App\Services\Places;

use App\Enums\PlaceKind;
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
     * How much of a word must be the same. Chosen on the names of streets from real listings: when
     * the bot is not sure, the right one is always among the offered. With less come random streets.
     */
    private const ALIKE = 0.7;

    /** As many as a person can choose from */
    public const MAX_ALIKE = 5;

    /**
     * @param  PlaceKind|null  $kind  null: any of them
     * @param  bool  $withHidden  also those an admin has hidden: they are not offered for a new
     *                            search, but a listing may be there, and an old search still looks for it
     */
    public function find(City $city, string $text, ?PlaceKind $kind = null, bool $withHidden = false): FoundPlaces
    {
        $places = $this->places($city, $kind, $withHidden);
        $names = $this->names($text);
        $found = $this->sure($places, $names);
        if ($found->isNotEmpty()) {
            return new FoundPlaces($found, $this->otherNames($found, $names), isSure: true);
        }

        $alike = collect($names)
            ->flatMap(fn (PlaceName $name) => $this->alike($places, $name))
            ->unique('id')
            ->take(self::MAX_ALIKE)
            ->values();

        return new FoundPlaces($alike, $this->otherNames($alike, $names), isSure: false);
    }

    /**
     * For listings and validation only: alike names and display aliases cannot prove a match.
     */
    public function findSure(City $city, string $text, ?PlaceKind $kind = null, bool $withHidden = false): FoundPlaces
    {
        $found = $this->sure($this->places($city, $kind, $withHidden), $this->names($text));

        return new FoundPlaces($found, [], isSure: $found->isNotEmpty());
    }

    /**
     * Which names in a batch are known for sure. Read only the aliases, once per city and kind,
     * rather than looking up each place and its display names.
     *
     * @param  array<string>  $texts
     * @return list<string>
     */
    public function knownNames(City $city, array $texts, ?PlaceKind $kind = null, bool $withHidden = false): array
    {
        if ($texts === []) {
            return [];
        }

        $aliases = PlaceAlias::whereIn('place_id', $this->places($city, $kind, $withHidden)->select('id'))
            ->distinct()->pluck('normalized')->all();
        $whole = array_fill_keys($aliases, true);
        $byWord = [];
        foreach ($aliases as $alias) {
            $wholeWords = " {$alias} ";
            foreach (explode(' ', $alias) as $word) {
                $byWord[$word][] = $wholeWords;
            }
        }

        return array_values(array_filter($texts, function (string $text) use ($whole, $byWord): bool {
            $names = $this->names($text);
            foreach ($names as $name) {
                if (isset($whole[$name->normalized()])) {
                    return true;
                }
            }

            // Like part(): all the words have to be in one alias, not scattered across different names.
            foreach ($names as $name) {
                foreach ($byWord[$name->words[0]] ?? [] as $alias) {
                    if (array_all($name->words, fn (string $word): bool => str_contains($alias, " {$word} "))) {
                        return true;
                    }
                }
            }

            return false;
        }));
    }

    /**
     * @return Builder<Place>
     */
    private function places(City $city, ?PlaceKind $kind, bool $withHidden): Builder
    {
        return Place::whereBelongsTo($city)
            ->when($kind !== null, fn (Builder $places) => $places->where('kind', $kind))
            ->when(! $withHidden, fn (Builder $places) => $places->whereNull('hidden_at'));
    }

    /**
     * @return list<PlaceName>
     */
    private function names(string $text): array
    {
        // A site adds the old name: "Толвінського(Леваневського) туп."
        preg_match('/\(([^)]+)\)/u', $text, $old);

        return array_values(array_filter(
            [PlaceName::of((string) preg_replace('/\([^)]*\)/u', ' ', $text)), PlaceName::of($old[1] ?? '')],
            fn (PlaceName $name) => $name->words !== [],
        ));
    }

    /**
     * @param  Builder<Place>  $places
     * @param  list<PlaceName>  $names
     * @return Collection<int, Place>
     */
    private function sure(Builder $places, array $names): Collection
    {
        foreach ([$this->whole(...), $this->part(...)] as $search) {
            foreach ($names as $name) {
                $found = $this->ofSameKind($search($places, $name), $name);
                if ($found->isNotEmpty()) {
                    return $found;
                }
            }
        }

        return collect();
    }

    /**
     * @param  Builder<Place>  $places
     * @return Collection<int, Place>
     */
    private function whole(Builder $places, PlaceName $name): Collection
    {
        return $this->named($places, fn (Builder $names) => $names->where('normalized', $name->normalized()));
    }

    /**
     * "Сахарова" is a word of "академіка сахарова", but "сад" is not of "садова".
     *
     * @param  Builder<Place>  $places
     * @return Collection<int, Place>
     */
    private function part(Builder $places, PlaceName $name): Collection
    {
        return $this->named($places, function (Builder $names) use ($name) {
            foreach ($name->words as $word) {
                $names->whereRaw("concat(' ', normalized, ' ') like ?", ["% {$word} %"]);
            }
        });
    }

    /**
     * A mistake or the other language: "Дерибасовская" for "Дерибасівська". The most alike go first.
     *
     * @param  Builder<Place>  $places
     * @return Collection<int, Place>
     */
    private function alike(Builder $places, PlaceName $name): Collection
    {
        $scores = [];
        $aliases = PlaceAlias::whereIn('place_id', $places->clone()->select('id'));
        foreach ($aliases->toBase()->get(['place_id', 'normalized']) as $alias) {
            $score = $this->likeness($name->words, explode(' ', $alias->normalized));
            if ($score >= self::ALIKE) {
                $scores[$alias->place_id] = max($score, $scores[$alias->place_id] ?? 0);
            }
        }

        return Place::findMany(array_keys($scores))
            // Equally alike: for "Школьная улица" a street goes before a lane
            ->sortByDesc(fn (Place $place) => [$scores[$place->id], PlaceName::of($place->name)->kind === ($name->kind ?? 'street')])
            ->values()
            ->toBase();
    }

    /**
     * The name of each place that is the most like the given one, when it is not the main name.
     *
     * @param  Collection<int, Place>  $places
     * @param  array<PlaceName>  $names
     * @return array<int, string>
     */
    private function otherNames(Collection $places, array $names): array
    {
        $aliases = PlaceAlias::whereIn('place_id', $places->pluck('id'))->orderBy('id')->get()->groupBy('place_id');

        $others = [];
        foreach ($places as $place) {
            $likeness = fn (string $normalized) => max([0.0, ...array_map(
                fn (PlaceName $name) => $this->likeness($name->words, explode(' ', $normalized)),
                $names,
            )]);
            // The first of the best ones: the main name goes before the others
            $best = $aliases->get($place->id)?->sortByDesc(fn (PlaceAlias $alias) => $likeness($alias->normalized))->first();

            if ($best !== null && $likeness(PlaceName::of($place->name)->normalized()) < $likeness($best->normalized)) {
                $others[$place->id] = $best->name;
            }
        }

        return $others;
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
     * @param  Builder<Place>  $places
     * @param  Closure(Builder<PlaceAlias>): mixed  $condition  for one of the names
     * @return Collection<int, Place>
     */
    private function named(Builder $places, Closure $condition): Collection
    {
        return $places->clone()->whereHas('names', $condition)->orderBy('name')->orderBy('id')->get()->toBase();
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
