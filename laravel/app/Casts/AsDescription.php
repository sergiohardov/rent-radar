<?php

namespace App\Casts;

use App\Ai\ModelUsage;
use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Enums\PlaceKind;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\Shape;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a Description in a JSON column.
 *
 * @implements CastsAttributes<Description, Description>
 */
final class AsDescription implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Description
    {
        if ($value === null) {
            return null;
        }

        $data = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        // The keys are the names of the properties, so only what is not a plain value is made again
        return new Description(...[
            ...$data,
            'housing' => Housing::from($data['housing']),
            'currency' => Currency::from($data['currency']),
            'euroTwoRoom' => EuroTwoRoomChoice::from($data['euroTwoRoom']),
            'places' => array_map(
                // Drafts from before the kinds have none
                fn (array $place) => new MentionedPlace(...[
                    // Drafts from before v0.16.0 keep the streets of a block, there is no such place now
                    ...array_diff_key($place, ['streets' => true]),
                    'kind' => PlaceKind::from($place['kind'] ?? 'district'),
                    'shape' => isset($place['shape']) ? new Shape($place['shape']['lines']) : null,
                ]),
                $data['places'],
            ),
            'wishes' => array_map(
                fn (array $wish) => new DescribedWish(...[...$wish, 'expected' => Answer::from($wish['expected'])]),
                $data['wishes'],
            ),
            'usage' => $data['usage'] === null ? null : new ModelUsage(...$data['usage']),
        ]);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
