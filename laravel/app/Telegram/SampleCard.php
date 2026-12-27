<?php

namespace App\Telegram;

use App\Matching\Condition;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Money\Currency;
use App\Questions\Answer;
use App\Sources\SourceName;
use Illuminate\Database\Eloquent\Collection;

/**
 * A card of an invented flat, to show what the bot does to someone who is not
 * in yet. The text is built by the same ListingCard, so it looks like a real one.
 */
final class SampleCard
{
    public function __construct(
        private readonly ListingCard $card,
    ) {}

    public function text(): string
    {
        // Neither is saved: a person outside must not see real listings, and the base must not have invented ones
        $listing = new Listing([
            'source' => SourceName::DimRia,
            'price' => 350,
            'currency' => Currency::Usd,
            'rooms' => 2,
            'floor' => 7,
            'floors_total' => 16,
            'address' => __('card.sample.address'),
            'description' => __('card.sample.description'),
        ]);
        $listing->setRelation('answers', new Collection([
            new ListingAnswer(['criterion_id' => 1, 'answer' => Answer::Yes, 'quote' => __('card.sample.quote')]),
            new ListingAnswer(['criterion_id' => 2, 'answer' => Answer::Unknown]),
        ]));
        $search = (new Search)->setRelation('wishes', new Collection([
            new SearchCriterion(['criterion_id' => 1, 'wish' => __('card.sample.wishes.cat'), 'expected' => Answer::Yes]),
            new SearchCriterion(['criterion_id' => 2, 'wish' => __('card.sample.wishes.dishwasher'), 'expected' => Answer::Yes]),
        ]));
        $decision = (new Decision(['unknown' => [Condition::Area], 'euro_two_room' => false]))
            ->setRelation('listing', $listing)
            ->setRelation('search', $search);

        return __('card.sample.intro')."\n\n".$this->card->text($decision);
    }
}
