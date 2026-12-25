<?php

namespace App\Models;

use App\Places\PlaceKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A place named in a search.
 *
 * @property int|null $place_id null when it is not in the directory
 * @property-read Place|null $place
 * @property PlaceKind $kind
 * @property string $mention in the words of the person
 * @property string|null $within
 * @property bool $wanted
 */
#[Fillable(['search_id', 'place_id', 'kind', 'mention', 'within', 'wanted'])]
class SearchPlace extends Model
{
    /**
     * @return BelongsTo<Place, $this>
     */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PlaceKind::class, 'wanted' => 'boolean'];
    }
}
