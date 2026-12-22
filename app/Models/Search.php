<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person is looking for. An empty condition means no limit.
 *
 * @property bool $not_last_floor
 * @property-read City $city a search always has a city: city_id is required
 */
#[Fillable([
    'city_id', 'price_max', 'rooms_min', 'rooms_max', 'floor_min', 'floor_max',
    'not_last_floor', 'area_min', 'area_max',
])]
class Search extends Model
{
    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['not_last_floor' => 'boolean'];
    }
}
