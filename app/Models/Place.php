<?php

namespace App\Models;

use App\Places\AsShape;
use App\Places\Shape;
use Database\Factories\PlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place people name when they look for a flat, for now a street. The names are not
 * unique: two streets of a city may share one.
 *
 * @property Shape $shape
 */
#[Fillable(['city_id', 'name', 'shape'])]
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
        return ['shape' => AsShape::class];
    }
}
