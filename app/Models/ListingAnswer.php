<?php

namespace App\Models;

use App\Questions\Answer;
use Database\Factories\ListingAnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What the listing says about a question. There is none until a model has answered.
 *
 * @property int $criterion_id
 * @property Answer $answer
 * @property string|null $quote
 */
#[Fillable(['listing_id', 'criterion_id', 'answer', 'quote'])]
class ListingAnswer extends Model
{
    /** @use HasFactory<ListingAnswerFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['answer' => Answer::class];
    }
}
