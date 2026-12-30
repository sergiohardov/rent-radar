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

    /** Of new cards on one site. It gives twice as many, but the old ones of all the cities are checked too */
    private const READ_PER_MINUTE = 10;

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
        return $this->hasUnreadList() || $this->unread()->exists();
    }

    /**
     * How long that will take, roughly.
     *
     * @return int|null null while the list itself is not read: nobody knows how many there are
     */
    public function minutesToCollect(): ?int
    {
        if ($this->hasUnreadList()) {
            return null;
        }

        // The sites are read at the same time
        $unread = $this->unread()->groupBy('source')->selectRaw('count(*) as unread')->pluck('unread')->max();

        return (int) ceil($unread / self::READ_PER_MINUTE);
    }

    private function hasUnreadList(): bool
    {
        return $this->catalogues()->whereNull('baseline_at')->isNotEmpty();
    }

    /**
     * @return Builder<Listing>
     */
    private function unread(): Builder
    {
        return Listing::where('city_id', $this->id)
            ->whereIn('source', $this->catalogues()->pluck('source'))
            // One that cannot be read must not keep the whole city waiting
            ->where('check_failures', 0)
            ->where(fn (Builder $unread) => $unread->where('status', 'pending')
                ->orWhere(fn (Builder $old) => $old->where('status', 'active')->where('last_checked_at', '<', now()->subHours(Listing::SHOWN_HOURS))));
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
