<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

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
        $request = self::webRequest();
        $cached = $request?->attributes->get(self::class);

        if ($cached instanceof self) {
            return clone $cached;
        }

        $settings = self::find(self::ONLY_ID) ?? (new self)->forceFill(['id' => self::ONLY_ID]);
        // A clone keeps unsaved changes made by callers out of the request snapshot.
        $request?->attributes->set(self::class, clone $settings);

        return $settings;
    }

    protected static function booted(): void
    {
        // A change in the panel must be visible even in the same request.
        static::saved(fn () => self::webRequest()?->attributes->remove(self::class));
        static::deleted(fn () => self::webRequest()?->attributes->remove(self::class));
    }

    private static function webRequest(): ?Request
    {
        $request = request();

        // Console commands and queue workers must always read fresh settings.
        return $request->route() === null ? null : $request;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bot_token' => 'encrypted', 'openai_key' => 'encrypted'];
    }
}
