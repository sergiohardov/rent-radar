<?php

namespace App\Models;

use App\Questions\Answer;
use Database\Factories\SearchCriterionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A wish of a search. Two people may ask one question and want different answers:
 * one looks for a flat with furniture, another without.
 *
 * @property int $criterion_id
 * @property-read Criterion $criterion a wish always has a question: criterion_id is required
 * @property string $wish
 * @property Answer $expected yes or no
 * @property bool $required the opposite answer rejects the listing
 */
#[Fillable(['search_id', 'criterion_id', 'wish', 'expected', 'required'])]
class SearchCriterion extends Model
{
    /** @use HasFactory<SearchCriterionFactory> */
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
        return ['expected' => Answer::class, 'required' => 'boolean'];
    }
}
