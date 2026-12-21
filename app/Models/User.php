<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A person who uses the bot. Telegram tells us who they are, so there is no password.
 */
#[Fillable(['telegram_id', 'name', 'username'])]
class User extends Model
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime'];
    }
}
