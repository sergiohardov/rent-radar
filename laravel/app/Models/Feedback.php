<?php

namespace App\Models;

use App\Enums\Answer;
use App\Enums\FeedbackReason;
use App\Enums\FeedbackStatus;
use App\Telegram\ListingCard;
use App\Telegram\SearchSummary;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person says that the bot has sent them a wrong flat. The bot changes nothing by it:
 * one mistaken complaint would spoil the cards of the others. An admin looks at it.
 *
 * @property FeedbackReason $reason
 * @property FeedbackStatus $status
 * @property int|null $criterion_id
 * @property Answer|null $right_answer what the model had to say about the wish
 * @property string|null $comment
 * @property array{card: string, search: string, listing: array<string, mixed>, answers: list<array{question: string, answer: string, quote: string|null}>} $snapshot
 * @property-read User $user
 * @property-read Listing|null $listing
 * @property-read Criterion|null $criterion
 */
#[Fillable(['user_id', 'decision_id', 'listing_id', 'reason', 'criterion_id', 'right_answer', 'comment', 'snapshot', 'status'])]
class Feedback extends Model
{
    protected $table = 'feedback';

    /** What the decision was made by */
    private const LISTING = [
        'url', 'title', 'description', 'address', 'street', 'district', 'complex', 'text_places', 'details',
        'price', 'currency', 'rooms', 'floor', 'floors_total', 'area',
    ];

    /**
     * One for a card: another press changes the reason, until an admin has looked at it.
     */
    public static function give(Decision $decision, FeedbackReason $reason, ?int $criterionId = null): self
    {
        $feedback = self::firstOrNew(['decision_id' => $decision->id]);
        if ($feedback->exists && $feedback->status !== FeedbackStatus::New && $feedback->reason->isAboutBot()) {
            return $feedback;
        }

        $feedback->fill([
            'user_id' => $decision->search->user_id,
            'listing_id' => $decision->listing_id,
            'reason' => $reason,
            'criterion_id' => $criterionId,
            'status' => $reason->isAboutBot() ? FeedbackStatus::New : FeedbackStatus::Rejected,
            'snapshot' => self::snapshotOf($decision),
        ])->save();

        return $feedback;
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshotOf(Decision $decision): array
    {
        return [
            'card' => html_entity_decode(strip_tags(app(ListingCard::class)->text($decision))),
            'search' => app(SearchSummary::class)->plain($decision->search),
            'listing' => $decision->listing->only(self::LISTING),
            'answers' => array_values($decision->listing->answers()->with('criterion')->get()->map(fn (ListingAnswer $answer) => [
                'question' => $answer->criterion->question,
                'answer' => $answer->answer->value,
                'quote' => $answer->quote,
            ])->all()),
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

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
        return ['reason' => FeedbackReason::class, 'status' => FeedbackStatus::class, 'right_answer' => Answer::class, 'snapshot' => 'array'];
    }
}
