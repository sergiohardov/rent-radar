<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A person who uses the bot. Telegram tells us who they are, so there is no password.
 */
#[Fillable(['telegram_id', 'name', 'username'])]
class User extends Model
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    /** Since the last message or button about the search */
    private const BUSY_MINUTES = 5;

    /**
     * One search per person: the bot keeps to it, the table does not forbid more.
     *
     * @return HasOne<Search, $this>
     */
    public function search(): HasOne
    {
        return $this->hasOne(Search::class);
    }

    /**
     * @return HasOne<SearchDraft, $this>
     */
    public function searchDraft(): HasOne
    {
        return $this->hasOne(SearchDraft::class);
    }

    /**
     * @return HasManyThrough<Decision, Search, $this>
     */
    public function decisions(): HasManyThrough
    {
        return $this->hasManyThrough(Decision::class, Search::class);
    }

    /**
     * What the model has read for this person.
     *
     * @return HasMany<ModelCall, $this>
     */
    public function modelCalls(): HasMany
    {
        return $this->hasMany(ModelCall::class);
    }

    /**
     * What the model has read for this person, alone or together with others.
     *
     * @return BelongsToMany<ModelCall, $this>
     */
    public function sharedCalls(): BelongsToMany
    {
        return $this->belongsToMany(ModelCall::class, 'model_call_shares')->withPivot('cost');
    }

    /**
     * Whether the person is in the middle of describing or changing a search. A card now would
     * push that message away. They may have left it, so it counts only for a few minutes.
     */
    public function isBusyWithSearch(): bool
    {
        return $this->searchDraft()->where('updated_at', '>', now()->subMinutes(self::BUSY_MINUTES))->exists();
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    public function block(): void
    {
        $this->forceFill(['blocked_at' => now()])->save();
    }

    public function unblock(): void
    {
        $this->forceFill(['blocked_at' => null])->save();
    }

    public function markBotBlocked(): void
    {
        $this->forceFill(['bot_blocked_at' => now()])->save();
    }

    public function markBotUnblocked(): void
    {
        $this->forceFill(['bot_blocked_at' => null])->save();
    }

    /**
     * Whether the bot may write to the person: neither side has closed the chat.
     */
    public function isReachable(): bool
    {
        return $this->blocked_at === null && $this->bot_blocked_at === null;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function reachable(Builder $query): void
    {
        $query->whereNull('blocked_at')->whereNull('bot_blocked_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime', 'bot_blocked_at' => 'datetime'];
    }
}
