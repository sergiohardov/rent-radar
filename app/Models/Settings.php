<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * What an admin changes in the panel. There is only one row.
 * The keys are encrypted in the database, so a copy of it does not give them away.
 *
 * @property string|null $bot_token
 * @property string|null $bot_username without @
 * @property string|null $openai_key
 * @property int $daily_limit_cents for questions about listings
 * @property int $description_limit_cents for what people write to the bot
 * @property string|null $technical_email for letters about the work of the app, without it there are none
 */
#[Fillable(['bot_token', 'bot_username', 'openai_key', 'daily_limit_cents', 'description_limit_cents', 'technical_email'])]
#[Hidden(['bot_token', 'openai_key'])]
class Settings extends Model
{
    private const ONLY_ID = 1;

    /**
     * The same defaults as the columns, before the row is there.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['daily_limit_cents' => 50, 'description_limit_cents' => 20];

    public static function current(): self
    {
        return self::find(self::ONLY_ID) ?? (new self)->forceFill(['id' => self::ONLY_ID]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bot_token' => 'encrypted', 'openai_key' => 'encrypted'];
    }
}
