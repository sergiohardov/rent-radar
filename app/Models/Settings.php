<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * What an admin changes in the panel. There is only one row.
 *
 * @property string|null $openai_key encrypted in the database, so a copy of it does not give the key away
 */
#[Fillable(['openai_key'])]
#[Hidden(['openai_key'])]
class Settings extends Model
{
    private const ONLY_ID = 1;

    public static function current(): self
    {
        return self::find(self::ONLY_ID) ?? (new self)->forceFill(['id' => self::ONLY_ID]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['openai_key' => 'encrypted'];
    }
}
