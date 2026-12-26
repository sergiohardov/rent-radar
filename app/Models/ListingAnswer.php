<?php

namespace App\Models;

use App\Questions\Answer;
use Database\Factories\ListingAnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the listing says about a question. There is none until a model has answered.
 *
 * @property int $criterion_id
 * @property Answer $answer
 * @property string|null $quote
 * @property-read Criterion $criterion criterion_id is required
 */
#[Fillable(['listing_id', 'criterion_id', 'answer', 'quote'])]
class ListingAnswer extends Model
{
    /** @use HasFactory<ListingAnswerFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Criterion, $this>
     */
    public function criterion(): BelongsTo
    {
        return $this->belongsTo(Criterion::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['answer' => Answer::class];
    }
}
