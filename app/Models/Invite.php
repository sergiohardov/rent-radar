<?php

namespace App\Models;

use App\Telegram\BotAccount;
use Database\Factories\InviteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A link that lets new people into the bot.
 *
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 */
#[Fillable(['note', 'max_uses', 'expires_at'])]
class Invite extends Model
{
    /** @use HasFactory<InviteFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // The code is random, so nobody can guess someone else's link
        static::creating(function (Invite $invite): void {
            $invite->code ??= Str::random(12);
        });
    }

    /**
     * Telegram opens the bot and sends it "/start <code>".
     *
     * @return string|null null until an admin has set the bot
     */
    public function link(): ?string
    {
        $bot = app(BotAccount::class)->username();

        return $bot !== null ? "https://t.me/{$bot}?start={$this->code}" : null;
    }

    /**
     * People who came by this invite. Their number is counted, not stored, so it is always right.
     *
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Remembers a new person if the invite with this code still works, otherwise returns null.
     *
     * @param  array{name: string, username: string|null}  $profile
     */
    public static function accept(string $code, int $telegramId, array $profile): ?User
    {
        return DB::transaction(function () use ($code, $telegramId, $profile): ?User {
            // Others with the same invite wait here, so two people cannot take the last place
            $invite = self::where('code', $code)->lockForUpdate()->first();

            // The same person may have tapped the link twice, and the first tap let them in
            $user = User::firstWhere('telegram_id', $telegramId);

            if ($user !== null || $invite === null || ! $invite->isOpen()) {
                return $user;
            }

            return $invite->users()->create(['telegram_id' => $telegramId, ...$profile]);
        });
    }

    public function isOpen(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && $this->users()->count() < $this->max_uses;
    }

    public function revoke(): void
    {
        $this->forceFill(['revoked_at' => now()])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
