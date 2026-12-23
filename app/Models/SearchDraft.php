<?php

namespace App\Models;

use App\Descriptions\AsDescription;
use App\Descriptions\Description;
use App\Descriptions\DraftStep;
use Database\Factories\SearchDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A search the person is describing, or a change of the one they have. The whole talk is
 * here, see step(), so the person may close the chat and go on tomorrow.
 *
 * @property-read User $user
 * @property int|null $search_id the search to change, null for a new one
 * @property-read Search|null $search
 * @property string|null $text what the person wrote, corrections are added line by line
 * @property Description|null $description how the model understood it
 * @property int|null $city_id
 * @property-read City|null $city
 */
#[Fillable(['search_id', 'text', 'description', 'city_id'])]
class SearchDraft extends Model
{
    /** @use HasFactory<SearchDraftFactory> */
    use HasFactory;

    /** Shorter says nothing about a flat */
    public const MIN_LENGTH = 10;

    /** Of one message */
    public const MAX_LENGTH = 1000;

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
     * @return BelongsTo<Search, $this>
     */
    public function search(): BelongsTo
    {
        return $this->belongsTo(Search::class);
    }

    public function step(): DraftStep
    {
        return match (true) {
            $this->description !== null => $this->city_id === null ? DraftStep::City : DraftStep::Confirm,
            $this->search_id !== null => DraftStep::Change,
            $this->text !== null => DraftStep::Retry,
            default => DraftStep::Describe,
        };
    }

    /**
     * The model reads the whole talk each time: "no, better optional" means nothing alone. The
     * words before the colon are explained to it in DescriptionAgent.
     */
    public function textWith(string $message): string
    {
        return match ($this->step()) {
            DraftStep::Describe, DraftStep::Retry => $message,
            DraftStep::City => "{$this->text}\nМісто: {$message}",
            DraftStep::Change, DraftStep::Confirm => "{$this->text}\nВиправлення: {$message}",
        };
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
     * A new search starts from nothing, a change - from the search as it is.
     */
    public function startOver(): void
    {
        $this->update(['text' => $this->search?->text, 'description' => null, 'city_id' => $this->search?->city_id]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['description' => AsDescription::class];
    }
}
