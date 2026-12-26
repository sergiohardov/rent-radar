<?php

namespace App\Models;

use App\Money\Currency;
use App\Places\PlaceKind;
use App\Sources\SourceName;
use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A listing from a site, saved once and shared by every search.
 *
 * @property SourceName $source
 * @property Currency|null $currency
 * @property float|null $area
 * @property bool|null $is_owner null when the site does not say, false: a realtor
 * @property string|null $original_key the same for its copies on other sites, see OriginalKey
 * @property string|null $street without the house, in the words of the site
 * @property string|null $district in the words of the site, a large or a small one
 * @property string|null $complex the residential complex, in the words of the site
 * @property list<array{kind: string, name: string}>|null $text_places where the flat is by its text, null when it was not read, see ReadPlaces
 * @property list<string> $details what the site keeps apart from the text, in words
 * @property list<string> $photo_urls
 * @property array<string, mixed> $raw
 * @property Carbon|null $published_at
 * @property-read City $city city_id is required
 */
#[Fillable([
    'source', 'external_id', 'original_key', 'city_id', 'url', 'title', 'description', 'address', 'street', 'district', 'complex', 'text_places', 'details',
    'price', 'currency', 'rooms', 'floor', 'floors_total', 'area', 'is_owner', 'photo_urls', 'raw', 'published_at',
])]
class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory;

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
     * @return list<string>
     */
    public function namedInText(PlaceKind $kind): array
    {
        return array_column(array_filter($this->text_places ?? [], fn (array $place) => $place['kind'] === $kind->value), 'name');
    }

    /**
     * Whether its text may tell more about the place than the site does.
     */
    public function shouldReadPlaces(): bool
    {
        return $this->text_places === null
            && $this->street === null
            && $this->complex === null
            && trim($this->title.$this->description) !== '';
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
            'source' => SourceName::class,
            'currency' => Currency::class,
            'area' => 'float',
            'is_owner' => 'boolean',
            'text_places' => 'array',
            'details' => 'array',
            'photo_urls' => 'array',
            'raw' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
