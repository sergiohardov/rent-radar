<?php

namespace App\Models;

use App\Matching\Condition;
use App\Matching\DecisionStatus;
use Database\Factories\DecisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A listing suits the fields of a search: the price, the rooms, the floor. There is
 * one per pair, and none when the fields do not suit. The wishes may still reject it.
 *
 * @property DecisionStatus $status
 * @property string|null $reason why it is rejected
 * @property Collection<int, Condition> $unknown
 * @property bool $euro_two_room
 * @property Carbon|null $sent_at
 * @property-read Search $search search_id is required
 * @property-read Listing $listing listing_id is required
 */
#[Fillable(['search_id', 'listing_id', 'status', 'reason', 'unknown', 'euro_two_room', 'sent_at', 'telegram_message_id'])]
class Decision extends Model
{
    /** @use HasFactory<DecisionFactory> */
    use HasFactory;

    /**
     * The same default as the column, before it is saved too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => 'approved'];

    /**
     * @return BelongsTo<Search, $this>
     */
    public function search(): BelongsTo
    {
        return $this->belongsTo(Search::class);
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DecisionStatus::class,
            'unknown' => AsEnumCollection::of(Condition::class),
            'euro_two_room' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }
}
