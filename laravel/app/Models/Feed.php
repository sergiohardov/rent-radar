<?php

namespace App\Models;

use App\Enums\SourceName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One site in one city: what to read, how the site names the city and how its polling goes.
 *
 * @property Carbon|null $baseline_at
 * @property Carbon|null $paused_until
 * @property SourceName $source
 * @property array<string, mixed> $params
 * @property bool $enabled
 * @property int $interval_minutes
 * @property list<string>|null $read_until_ids
 * @property Carbon|null $next_poll_at
 * @property Carbon|null $last_success_at
 * @property int $failures
 * @property string|null $last_error
 * @property-read City $city a feed always has a city: city_id is required
 */
#[Fillable(['source', 'params', 'enabled', 'interval_minutes'])]
class Feed extends Model
{
    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * A city nobody searches in is not read: its listings would suit no one. But not at once after the
     * last search, see City::KEPT_DAYS.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inUse(Builder $query): void
    {
        $query->where('enabled', true)
            ->whereHas('city', fn (Builder $city) => $city->where(fn (Builder $wanted) => $wanted
                ->whereHas('searches', fn (Builder $search) => $search->active())
                ->orWhere('last_searched_at', '>=', now()->subDays(City::KEPT_DAYS))));
    }

    /**
     * Those whose time has come, the most overdue first. A feed never polled is due at once.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function due(Builder $query): void
    {
        $query->inUse()
            ->where(fn (Builder $query) => $query->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()))
            // MariaDB puts empty values first, so never polled feeds go before overdue ones
            ->orderBy('next_poll_at')
            ->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'baseline_at' => 'datetime',
            'paused_until' => 'datetime',

            'source' => SourceName::class,
            'params' => 'array',
            'enabled' => 'boolean',
            'interval_minutes' => 'integer',
            'read_until_ids' => 'array',
            'next_poll_at' => 'datetime',
            'last_success_at' => 'datetime',
            'failures' => 'integer',
        ];
    }
}
