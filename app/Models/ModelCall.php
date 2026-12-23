<?php

namespace App\Models;

use Database\Factories\ModelCallFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One call to a language model. It is written once and never changed.
 *
 * @property int|null $listing_id
 * @property int $cost in millionths of a dollar
 * @property bool $failed there was no usable answer, though it may still be paid
 */
#[Fillable(['listing_id', 'model', 'input_tokens', 'output_tokens', 'cost', 'duration_ms', 'failed'])]
class ModelCall extends Model
{
    /** @use HasFactory<ModelCallFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed' => 'boolean'];
    }
}
