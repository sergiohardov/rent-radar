<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of the names of a place: the present one, the Russian one, the one before it was renamed.
 */
#[Fillable(['place_id', 'name', 'normalized'])]
class PlaceAlias extends Model
{
    protected $table = 'place_names';

    /**
     * @return BelongsTo<Place, $this>
     */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
