<?php

namespace App\Models;

use App\Sources\SourceName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One site in one city: what to read and how the site names the city.
 *
 * @property SourceName $source
 * @property array<string, mixed> $params
 */
#[Fillable(['source', 'params'])]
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => SourceName::class,
            'params' => 'array',
        ];
    }
}
