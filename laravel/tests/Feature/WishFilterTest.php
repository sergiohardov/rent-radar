<?php

use App\Enums\Answer;
use App\Models\Criterion;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Services\Matching\WishFilter;

/**
 * @return list<string>
 */
function reasonsFor(Answer $expected, bool $required, ?Answer $answer): array
{
    $criterion = Criterion::factory()->create();
    $listing = Listing::factory()->create();
    $search = Search::factory()->create();
    SearchCriterion::factory()->for($criterion)->create(['search_id' => $search->id, 'expected' => $expected, 'required' => $required]);
    if ($answer !== null) {
        ListingAnswer::factory()->create(['listing_id' => $listing->id, 'criterion_id' => $criterion->id, 'answer' => $answer, 'quote' => 'цитата']);
    }

    return (new WishFilter)->reasons($search, $listing);
}

it('rejects only by the opposite answer to a required wish', function (Answer $expected, bool $required, ?Answer $answer, bool $rejects) {
    expect(reasonsFor($expected, $required, $answer))->toBe($rejects ? ['Можна з котом: «цитата»'] : []);
})->with([
    'wants yes, no' => [Answer::Yes, true, Answer::No, true],
    'wants no, yes' => [Answer::No, true, Answer::Yes, true],
    'wants yes, yes' => [Answer::Yes, true, Answer::Yes, false],
    'wants no, no' => [Answer::No, true, Answer::No, false],
    'on conditions' => [Answer::Yes, true, Answer::Conditional, false],
    'not said' => [Answer::Yes, true, Answer::Unknown, false],
    'not asked yet' => [Answer::Yes, true, null, false],
    'only desirable' => [Answer::Yes, false, Answer::No, false],
]);
