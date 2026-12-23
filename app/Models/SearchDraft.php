<?php

namespace App\Models;

use App\Descriptions\AsDescription;
use App\Descriptions\Description;
use Database\Factories\SearchDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A search the person is describing. The bot sees by it where the talk has stopped, so
 * the person may close the chat and go on tomorrow:
 *
 * no text - the bot waits for the description;
 * no description - the model has not read the text;
 * no city - the bot has asked which one;
 * everything is there - the bot has shown how it understood.
 *
 * @property string|null $text what the person wrote
 * @property Description|null $description how the model understood it
 * @property int|null $city_id
 * @property-read City|null $city
 */
#[Fillable(['text', 'description', 'city_id'])]
class SearchDraft extends Model
{
    /** @use HasFactory<SearchDraftFactory> */
    use HasFactory;

    /** Shorter says nothing about a flat */
    public const MIN_LENGTH = 10;

    /** As the column holds */
    public const MAX_LENGTH = 1000;

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function needsText(): bool
    {
        return $this->text === null;
    }

    public function needsCity(): bool
    {
        return $this->description !== null && $this->city_id === null;
    }

    /**
     * To write it again from the start.
     */
    public function clear(): void
    {
        $this->update(['text' => null, 'description' => null, 'city_id' => null]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['description' => AsDescription::class];
    }
}
