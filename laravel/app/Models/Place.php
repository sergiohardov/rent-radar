<?php

namespace App\Models;

use App\Casts\AsShape;
use App\Enums\NeighbourTrust;
use App\Enums\PlaceKind;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use Database\Factories\PlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A place people name when they look for a flat: a street, a district or a complex. The names are not
 * unique: two streets of a city may share one.
 *
 * @property PlaceKind $kind
 * @property bool $is_borough one of the few large districts a city is officially divided into
 * @property NeighbourTrust $neighbour_trust only for a district, the bot finds it itself
 * @property string|null $street of a complex, in the words of the site
 * @property Shape|null $shape only for a street: the map has no boundary for most of the rest
 * @property Carbon|null $hidden_at the bot does not offer it for a new search any more
 * @property-read City $city
 */
#[Fillable(['city_id', 'kind', 'name', 'is_borough', 'street', 'shape'])]
class Place extends Model
{
    /** @use HasFactory<PlaceFactory> */
    use HasFactory;

    /**
     * The same default as the column, before it is saved too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['neighbour_trust' => 'full'];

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
     * One more name to find it by. "вул. Садова" and "Садова вулиця" are one name.
     */
    public function addName(string $name): PlaceAlias
    {
        return $this->names()->firstOrCreate(['normalized' => PlaceName::of($name)->normalized()], ['name' => $name]);
    }

    /**
     * All the names but the main one.
     *
     * @return Collection<int, string>
     */
    public function otherNames(): Collection
    {
        return $this->names->pluck('name')->reject($this->name)->values()->toBase();
    }

    /**
     * Those that are not in the list are deleted.
     *
     * @param  array<string>  $names
     */
    public function setOtherNames(array $names): void
    {
        $kept = array_map(fn (string $name) => $this->addName(trim($name))->id, [$this->name, ...$names]);

        $this->names()->whereKeyNot($kept)->delete();
        $this->unsetRelation('names');
    }

    /**
     * By any name in any of the languages, also by a part of a word.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function named(Builder $query, string $search): void
    {
        $words = PlaceName::of($search)->words;

        $words === []
            ? $query->whereLike('name', "%{$search}%")
            : $query->whereHas('names', function (Builder $names) use ($words): void {
                foreach ($words as $word) {
                    $names->whereLike('normalized', "%{$word}%");
                }
            });
    }

    public function hide(): void
    {
        $this->forceFill(['hidden_at' => now()])->save();
    }

    public function unhide(): void
    {
        $this->forceFill(['hidden_at' => null])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PlaceKind::class, 'is_borough' => 'boolean', 'neighbour_trust' => NeighbourTrust::class, 'shape' => AsShape::class, 'hidden_at' => 'datetime'];
    }
}
