<?php

namespace App\Models;

use Database\Factories\CityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A city people search in. Its sites are its feeds.
 *
 * @property int|null $osm_id the boundary of the city in OpenStreetMap, its places are read inside
 */
#[Fillable(['name', 'region', 'osm_id'])]
class City extends Model
{
    /** @use HasFactory<CityFactory> */
    use HasFactory;

    /**
     * @return HasMany<Feed, $this>
     */
    public function feeds(): HasMany
    {
        return $this->hasMany(Feed::class);
    }

    /**
     * @return HasMany<Search, $this>
     */
    public function searches(): HasMany
    {
        return $this->hasMany(Search::class);
    }

    /**
     * @return HasMany<Place, $this>
     */
    public function places(): HasMany
    {
        return $this->hasMany(Place::class);
    }

    /**
     * Cities the bot can search in: at least one site is read there.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function searchable(Builder $query): void
    {
        $query->whereHas('feeds', fn (Builder $feed) => $feed->where('enabled', true));
    }
}
