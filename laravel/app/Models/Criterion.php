<?php

namespace App\Models;

use Database\Factories\CriterionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A question about a flat that a language model answers from the listing:
 * "Чи можна жити з котом?". People who want the same share it.
 */
#[Fillable(['question'])]
class Criterion extends Model
{
    /** @use HasFactory<CriterionFactory> */
    use HasFactory;

    /**
     * @return HasMany<SearchCriterion, $this>
     */
    public function wishes(): HasMany
    {
        return $this->hasMany(SearchCriterion::class);
    }

    /**
     * @return HasMany<ListingAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(ListingAnswer::class);
    }

    /**
     * Two people have asked one thing in different words. The searches with this question ask the
     * other one from now on, and what is already answered is not paid for again.
     */
    public function mergeInto(self $other): void
    {
        DB::transaction(function () use ($other): void {
            // Where both are, the other one stays
            $this->wishes()->whereNotIn('search_id', $other->wishes()->select('search_id'))->update(['criterion_id' => $other->id]);
            $this->answers()->whereNotIn('listing_id', $other->answers()->select('listing_id'))->update(['criterion_id' => $other->id]);
            Feedback::where('criterion_id', $this->id)->update(['criterion_id' => $other->id]);

            $this->delete();
        });
    }
}
