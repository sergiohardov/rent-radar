<?php

namespace App\Places;

use App\Models\City;
use App\Models\Place;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finds a place in the directory by a name as people and sites write it. There may be several:
 * two streets with one name, or only a part of the name is given. Who asks decides what to do.
 */
final class FindPlaces
{
    /**
     * @return Collection<int, Place>
     */
    public function find(City $city, string $text): Collection
    {
        // A site adds the old name: "Толвінського(Леваневського) туп."
        preg_match('/\(([^)]+)\)/u', $text, $old);
        $names = [(string) preg_replace('/\([^)]*\)/u', ' ', $text), $old[1] ?? ''];

        // The full name is better than a part of it, in any of the two
        foreach (['=', 'like'] as $match) {
            foreach ($names as $name) {
                $found = $this->search($city, PlaceName::of($name), isWhole: $match === '=');
                if ($found->isNotEmpty()) {
                    return $found;
                }
            }
        }

        return new Collection;
    }

    /**
     * @return Collection<int, Place>
     */
    private function search(City $city, PlaceName $name, bool $isWhole): Collection
    {
        if ($name->normalized === '') {
            return new Collection;
        }

        $places = $city->places()
            ->whereHas('names', function (Builder $names) use ($name, $isWhole) {
                if ($isWhole) {
                    $names->where('normalized', $name->normalized);

                    return;
                }

                // "Сахарова" is a word of "академіка сахарова", but "сад" is not of "садова"
                foreach (explode(' ', $name->normalized) as $word) {
                    $names->whereRaw("concat(' ', normalized, ' ') like ?", ['% '.addcslashes($word, '%_\\').' %']);
                }
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        // "вул. Нафтовиків" is not the lane with this name. But the kind may be wrong or have changed
        $sameKind = $places->filter(fn (Place $place) => PlaceName::of($place->name)->kind === $name->kind);

        return ($name->kind !== null && $sameKind->isNotEmpty() ? $sameKind : $places)->values()->toBase();
    }
}
