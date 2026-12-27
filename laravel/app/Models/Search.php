<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\SearchStatus;
use Database\Factories\SearchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What a person is looking for. An empty condition means no limit.
 *
 * @property Carbon|null $started_at
 * @property int $user_id
 * @property SearchStatus $status
 * @property string|null $text what the person wrote, null when the search was not created in the bot
 * @property Currency $price_currency
 * @property EuroTwoRoomChoice $euro_two_room
 * @property bool $not_last_floor
 * @property-read User $user whose search it is: user_id is required
 * @property-read City $city a search always has a city: city_id is required
 */
#[Fillable([
    'started_at', 'remaining', 'user_id', 'city_id', 'status', 'text', 'price_max', 'price_currency', 'rooms_min', 'rooms_max',
    'euro_two_room', 'floor_min', 'floor_max', 'not_last_floor', 'area_min', 'area_max',
])]
class Search extends Model
{
    /** @use HasFactory<SearchFactory> */
    use HasFactory;

    /**
     * A new search gets the same defaults as the columns, before it is saved too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'active', 'price_currency' => 'UAH', 'euro_two_room' => 'flag'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * What a language model looks for in the text of a listing, in the order the person named it.
     *
     * @return HasMany<SearchCriterion, $this>
     */
    public function wishes(): HasMany
    {
        return $this->hasMany(SearchCriterion::class)->orderBy('id');
    }

    /**
     * @return HasMany<SearchPlace, $this>
     */
    public function places(): HasMany
    {
        return $this->hasMany(SearchPlace::class)->orderBy('id');
    }

    /**
     * @return HasMany<Decision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(Decision::class);
    }

    /**
     * A changed or paused search must decide again about the unsent catalog cards.
     * Listings without a status belong to the old feed reader.
     */
    public function clearUnsentCatalogDecisions(): void
    {
        $this->decisions()->whereNull('sent_at')->whereHas('listing', fn ($query) => $query->whereNotNull('status'))->delete();
    }

    public function isPaused(): bool
    {
        return $this->status === SearchStatus::Paused;
    }

    /**
     * Searches worth looking for: not paused, and the owner can get a card.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', SearchStatus::Active)
            ->whereHas('user', fn (Builder $user) => $user->reachable());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',

            'status' => SearchStatus::class,
            'price_currency' => Currency::class,
            'euro_two_room' => EuroTwoRoomChoice::class,
            'not_last_floor' => 'boolean',
        ];
    }
}
