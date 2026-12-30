<?php

namespace App\Models;

use App\Casts\AsDescription;
use App\Enums\DraftStep;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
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
 * @property int|null $telegram_message_id where the bot shows this draft now
 */
#[Fillable(['search_id', 'text', 'description', 'city_id', 'telegram_message_id'])]
class SearchDraft extends Model
{
    /** @use HasFactory<SearchDraftFactory> */
    use HasFactory;

    /** Shorter says nothing about a flat */
    public const MIN_LENGTH = 10;

    /** Starts the line of a correction */
    private const CORRECTION = 'Виправлення: ';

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
            $this->description !== null => match (true) {
                $this->city_id === null => DraftStep::City,
                $this->unclearPlace() !== null => DraftStep::Place,
                default => DraftStep::Confirm,
            },
            $this->search_id !== null => DraftStep::Change,
            $this->text !== null => DraftStep::Retry,
            default => DraftStep::Describe,
        };
    }

    /**
     * The bot asks about one place at a time.
     */
    public function unclearPlace(): ?MentionedPlace
    {
        return array_find($this->description->places ?? [], fn (MentionedPlace $place) => ! $place->isSettled);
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
            DraftStep::Place => "{$this->text}\nМісце «{$this->unclearPlace()?->mention}»: {$message}",
            DraftStep::Change, DraftStep::Confirm => "{$this->text}\n".self::CORRECTION.$message,
        };
    }

    /**
     * Whether there are conditions to change by buttons, without the model.
     */
    public function canBeEdited(): bool
    {
        return in_array($this->step(), [DraftStep::Change, DraftStep::Confirm], true);
    }

    /**
     * The conditions as they are now: what the person has changed, otherwise those of their search.
     */
    public function current(): ?Description
    {
        return $this->description ?? ($this->search === null ? null : Description::of($this->search));
    }

    /**
     * The search as it would be with these conditions. It is not saved.
     */
    public function asSearch(): ?Search
    {
        return $this->canBeEdited() && $this->city !== null ? $this->current()?->search($this->city) : null;
    }

    /**
     * A change made by buttons, not in words. It goes to the text too: the model reads all of it
     * at the next correction and would bring the old value back.
     *
     * @param  array<string, string>  $was  the conditions in words before the change
     * @param  array<string, string>  $now  and after it, by the same keys. A key that is only here adds a line
     */
    public function edit(Description $description, array $was, array $now): void
    {
        $lines = explode("\n", (string) $this->text);

        foreach (array_diff_assoc($now, $was) as $condition => $line) {
            // Pressed many times: one line for a condition, not ten
            $old = isset($was[$condition]) ? array_search(self::CORRECTION.$was[$condition], $lines, true) : false;
            if ($old !== false) {
                unset($lines[$old]);
            }
            $lines[] = self::CORRECTION.$line;
        }

        $this->update(['text' => implode("\n", $lines), 'description' => $description]);
    }

    /**
     * Changes with every reading. A button knows for which one it was made: pressed under
     * an old message, it must not confirm what the person has not seen there.
     */
    public function version(): string
    {
        return substr(md5($this->text.$this->city_id.json_encode($this->description?->places)), 0, 8);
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
