<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A person who uses the bot. Telegram tells us who they are, so there is no password.
 */
#[Fillable(['telegram_id', 'name', 'username'])]
class User extends Model
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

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
