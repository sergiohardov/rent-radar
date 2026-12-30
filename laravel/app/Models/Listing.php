<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\SourceName;
use App\Services\Places\Shape;
use Closure;
use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A listing from a site, saved once and shared by every search.
 *
 * @property Carbon|null $actualized_at
 * @property Carbon|null $last_changed_at
 * @property Carbon|null $inactive_at
 * @property Carbon|null $last_checked_at
 * @property Carbon|null $next_check_at
 * @property Carbon|null $requested_at
 * @property SourceName $source
 * @property Currency|null $currency
 * @property float|null $area
 * @property bool|null $is_owner null when the site does not say, false: a realtor
 * @property string|null $original_key the same for its copies on other sites, see OriginalKey
 * @property string|null $street without the house, in the words of the site
 * @property string|null $district in the words of the site, a large or a small one
 * @property string|null $complex the residential complex, in the words of the site
 * @property float|null $latitude the point of the house on the map of the site, see RawListing
 * @property float|null $longitude
 * @property array{districts: list<list<string>>, boroughs: list<list<string>>}|null $nearby_districts what the site names at the houses around, see Neighbours
 * @property list<string> $details what the site keeps apart from the text, in words
 * @property list<string> $photo_urls
 * @property array<string, mixed> $raw
 * @property Carbon|null $published_at
 * @property-read City $city city_id is required
 */
#[Fillable([
    'status', 'last_checked_at', 'last_changed_at', 'next_check_at', 'inactive_at', 'requested_at', 'actualized_at', 'missing', 'check_failures', 'last_error',
    'source', 'external_id', 'original_key', 'city_id', 'url', 'title', 'description', 'address', 'street', 'district', 'complex', 'latitude', 'longitude', 'nearby_districts', 'details',
    'price', 'currency', 'rooms', 'floor', 'floors_total', 'area', 'is_owner', 'photo_urls', 'raw', 'published_at',
])]
class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory;

    /** After so many hours without a check nobody can say that the flat is still free, and people do not see it */
    public const SHOWN_HOURS = 48;

    /** What the model reads: when it changes, the answers of the model are old */
    public const TEXT = ['title', 'description', 'address', 'details'];

    /**
     * The same default as the column, before it is saved too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['details' => '[]'];

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return HasMany<ListingAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(ListingAnswer::class);
    }

    /**
     * @return HasMany<Decision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(Decision::class);
    }

    /**
     * Saves what the model has told about the listing, unless the text has changed while the model was
     * reading it: the cards are read at the same time, and what was said about the old text is not true.
     *
     * @return bool whether it is saved
     */
    public function saveIfSameText(Closure $save): bool
    {
        return DB::transaction(function () use ($save) {
            if (self::lockForUpdate()->find($this->id)?->only(self::TEXT) !== $this->only(self::TEXT)) {
                return false;
            }
            $save();

            return true;
            // The model is paid already, so its answer is not lost when the database stops one of two processes
        }, attempts: 3);
    }

    /**
     * The house on the map, when the site gives it.
     */
    public function point(): ?Shape
    {
        return $this->latitude === null || $this->longitude === null ? null : Shape::point($this->latitude, $this->longitude);
    }

    /**
     * Whether the site gives the number of the house: "вул. Генуезька, 1 · Аркадія". Without it the point is
     * somewhere on the street.
     */
    public function hasHouse(): bool
    {
        return $this->street !== null && str_starts_with((string) $this->address, "{$this->street}, ");
    }

    /**
     * Where the link leads: ЛУН sends people to the site it took the listing from.
     */
    public function siteName(): string
    {
        if ($this->source !== SourceName::Lun) {
            return $this->source->label();
        }

        $host = preg_replace('/^www\./', '', (string) parse_url($this->url, PHP_URL_HOST));

        return match ($host) {
            'olx.ua' => SourceName::Olx->label(),
            'dom.ria.com' => SourceName::DimRia->label(),
            'lun.ua', '', null => SourceName::Lun->label(),
            default => $host,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actualized_at' => 'datetime',
            'last_changed_at' => 'datetime',
            'inactive_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'requested_at' => 'datetime',

            'missing' => 'boolean',
            'source' => SourceName::class,
            'currency' => Currency::class,
            'area' => 'float',
            'latitude' => 'float',
            'longitude' => 'float',
            'nearby_districts' => 'array',
            'is_owner' => 'boolean',
            'details' => 'array',
            'photo_urls' => 'array',
            'raw' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
