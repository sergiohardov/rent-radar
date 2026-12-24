<?php

namespace App\Descriptions;

use Illuminate\Support\Str;

/**
 * What a correction changes. The model reads the whole talk again and may lose something said
 * before, so its answer is not taken as it is: what the person has not touched stays.
 */
final readonly class Correction
{
    /** What the model may call changed => the properties of Description it is about */
    public const CONDITIONS = [
        'city' => ['cities'],
        'price' => ['priceMax', 'currency'],
        'rooms' => ['roomsMin', 'roomsMax', 'euroTwoRoom'],
        // Apart, so that "not the first" does not take "up to the 10th" away
        'floor_min' => ['floorMin'],
        'floor_max' => ['floorMax'],
        'not_last_floor' => ['notLastFloor'],
        'area_min' => ['areaMin'],
        'area_max' => ['areaMax'],
        'wishes' => ['wishes'],
        // A search does not keep them yet, they are only in the text: always as the model has read them
        'places' => [],
    ];

    /**
     * @param  list<string>  $changed  keys of CONDITIONS
     * @param  list<int>  $removedWishes  places in the list of the wishes before, from 0
     */
    public function __construct(
        private Description $before,
        private array $changed,
        private array $removedWishes,
    ) {}

    public function apply(Description $read): Description
    {
        $kept = [];
        foreach (self::CONDITIONS as $condition => $properties) {
            // The bot has just asked for the city, there is none to keep
            $isAsked = $condition === 'city' && count($this->before->cities) !== 1;

            if (! $isAsked && ! in_array($condition, $this->changed, true)) {
                foreach ($properties as $property) {
                    $kept[$property] = $this->before->{$property};
                }
            }
        }

        if ($this->removedWishes !== [] || in_array('wishes', $this->changed, true)) {
            $kept['wishes'] = $this->wishes($read->wishes);
        }

        return new Description(...[...get_object_vars($read), ...$kept]);
    }

    /**
     * A wish leaves only when the person has asked for that. The rest keep their order, new ones go after them.
     *
     * @param  list<DescribedWish>  $read
     * @return list<DescribedWish>
     */
    private function wishes(array $read): array
    {
        $new = [];
        foreach ($read as $wish) {
            $new[Str::lower($wish->question)] = $wish;
        }

        $wishes = [];
        foreach ($this->before->wishes as $place => $wish) {
            $question = Str::lower($wish->question);
            if (! in_array($place, $this->removedWishes, true)) {
                $wishes[] = $new[$question] ?? $wish;
            }
            unset($new[$question]);
        }

        return [...$wishes, ...array_values($new)];
    }
}
