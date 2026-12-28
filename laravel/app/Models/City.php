<?php

namespace App\Models;

use Database\Factories\CityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A city people search in. Its sites are its feeds.
 *
 * @property int|null $osm_id the boundary of the city in OpenStreetMap, its places are read inside
 * @property Carbon|null $last_searched_at when there was an active search here, to the hour
 */
#[Fillable(['name', 'region', 'osm_id'])]
class City extends Model
{
    /** @use HasFactory<CityFactory> */
    use HasFactory;

    /** A person comes back in some days, and to read a city anew takes hours: 12 for Kyiv */
    public const KEPT_DAYS = 14;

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
     * The sites whose listings in this city are kept all together.
     *
     * @return Collection<int, Feed>
     */
    public function catalogues(): Collection
    {
        return $this->feeds()->where('enabled', true)->get()->filter(fn (Feed $feed) => $feed->source->hasCatalogue());
    }

    /**
     * Whether the listings of the city are not all read yet: it takes hours after somebody has begun
     * to search here, and after a break too. Until then a search sees only a part of them.
     */
    public function isCollecting(): bool
    {
        $feeds = $this->catalogues();

        return $feeds->whereNull('baseline_at')->isNotEmpty() || Listing::where('city_id', $this->id)
            ->whereIn('source', $feeds->pluck('source'))
            // One that cannot be read must not keep the whole city waiting
            ->where('check_failures', 0)
            ->where(fn (Builder $unread) => $unread->where('status', 'pending')
                ->orWhere(fn (Builder $old) => $old->where('status', 'active')->where('last_checked_at', '<', now()->subHours(Listing::SHOWN_HOURS))))
            ->exists();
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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_searched_at' => 'datetime'];
    }
}
