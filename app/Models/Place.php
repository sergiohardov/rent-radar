<?php

namespace App\Models;

use App\Places\AsShape;
use App\Places\PlaceKind;
use App\Places\Shape;
use Database\Factories\PlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place people name when they look for a flat: a street or a district. The names are not
 * unique: two streets of a city may share one.
 *
 * @property PlaceKind $kind
 * @property bool $is_borough one of the few large districts a city is officially divided into
 * @property Shape|null $shape null for a district: the map has no boundary for most of them
 * @property-read City $city
 */
#[Fillable(['city_id', 'kind', 'name', 'is_borough', 'shape'])]
class Place extends Model
{
    /** @use HasFactory<PlaceFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * All the names it is found by, the main one too.
     *
     * @return HasMany<PlaceAlias, $this>
     */
    public function names(): HasMany
    {
        return $this->hasMany(PlaceAlias::class)->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PlaceKind::class, 'is_borough' => 'boolean', 'shape' => AsShape::class];
    }
}
