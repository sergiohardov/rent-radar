<?php

namespace App\Models;

use App\Enums\PlaceKind;
use App\Jobs\TellPlaceAdded;
use App\Services\Places\PlaceName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A place the bot does not know, and people have asked to add it. One for all who name it.
 *
 * @property PlaceKind $kind
 * @property string $mention in the words of the first person
 * @property-read City $city
 * @property-read Place|null $place what the admin has found or added, null when they declined
 * @property Carbon|null $closed_at
 */
#[Fillable(['city_id', 'kind', 'mention', 'normalized', 'place_id', 'closed_at'])]
class PlaceRequest extends Model
{
    /**
     * A declined one stays declined: the admin has already looked at it.
     */
    public static function ask(User $user, City $city, PlaceKind $kind, string $mention): bool
    {
        return DB::transaction(function () use ($user, $city, $kind, $mention) {
            $request = self::createOrFirst([
                'city_id' => $city->id,
                'kind' => $kind,
                'normalized' => PlaceName::of($mention)->normalized() ?: Str::lower($mention),
            ], ['mention' => $mention]);

            $request->users()->syncWithoutDetaching([$user->id]);

            return $request->closed_at === null;
        });
    }

    /**
     * From now on the bot finds the place by the words of the person too, and tells that to all
     * who have asked. The queue is in the same database, so nobody is told about what is not saved.
     */
    public function closeWith(Place $place): void
    {
        DB::transaction(function () use ($place) {
            $place->addName($this->mention);
            $this->update(['place_id' => $place->id, 'closed_at' => now()]);

            foreach ($this->users as $user) {
                TellPlaceAdded::dispatch($this, $user);
            }
        });
    }

    public function decline(): void
    {
        $this->update(['closed_at' => now()]);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /**
     * Who has asked.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => PlaceKind::class, 'closed_at' => 'datetime'];
    }
}
