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
 * everything is there - the bot has shown how it understood, and waits for a confirmation
 * or a correction.
 *
 * @property string|null $text what the person wrote, corrections are added line by line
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

    /** Of one message */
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
     * Whether everything is known and the person has only to agree.
     */
    public function isComplete(): bool
    {
        return $this->description !== null && $this->city_id !== null;
    }

    /**
     * Changes with every reading. A button knows for which one it was made: pressed under
     * an old message, it must not confirm what the person has not seen there.
     */
    public function version(): string
    {
        return substr(md5($this->text.$this->city_id), 0, 8);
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
