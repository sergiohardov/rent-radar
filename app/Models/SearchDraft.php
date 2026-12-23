<?php

namespace App\Models;

use Database\Factories\SearchDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A search the person is describing. The bot remembers by it what it has asked, so
 * the person may close the chat and go on tomorrow.
 *
 * @property string|null $text what the person wrote, null while the bot waits for it
 */
#[Fillable(['text'])]
class SearchDraft extends Model
{
    /** @use HasFactory<SearchDraftFactory> */
    use HasFactory;

    /** Shorter says nothing about a flat */
    public const MIN_LENGTH = 10;

    /** As the column holds */
    public const MAX_LENGTH = 1000;

    public function isWaiting(): bool
    {
        return $this->text === null;
    }
}
