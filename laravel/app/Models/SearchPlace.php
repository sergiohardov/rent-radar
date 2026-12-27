<?php

namespace App\Models;

use App\Casts\AsShape;
use App\Enums\PlaceKind;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\Shape;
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
 * @property int|null $radius how far from it may the flat be, in metres
 * @property Shape|null $shape of a block or a point: they are not in the directory
 */
#[Fillable(['search_id', 'place_id', 'kind', 'mention', 'within', 'wanted', 'radius', 'shape'])]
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
     * @return int|null in metres, null when the flat must be in the place itself
     */
    public function reach(): ?int
    {
        // For "район парка" the person may have chosen the park, and nobody lives there
        return $this->radius ?? ($this->place?->kind === PlaceKind::Landmark ? MentionedPlace::NEAR_METRES : null);
    }

    /**
     * Whether the bot looks for it: a place the person goes on without is in the search only by name.
     */
    public function isFound(): bool
    {
        return $this->place !== null || $this->shape !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PlaceKind::class, 'wanted' => 'boolean', 'shape' => AsShape::class];
    }
}
