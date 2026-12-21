<?php

namespace App\Models;

use Database\Factories\InviteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A link that lets new people into the bot.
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
     */
    public function link(): string
    {
        return "https://t.me/{$this->botName()}?start={$this->code}";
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

    private function botName(): string
    {
        return config()->string('nutgram.config.bot_name');
    }
}
