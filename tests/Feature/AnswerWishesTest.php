<?php

use App\Jobs\AnswerWishes;
use App\Jobs\MatchListing;
use App\Jobs\SendCard;
use App\Matching\DecisionStatus;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Questions\Answer;
use App\Questions\ListingReader;
use App\Questions\ModelAnswer;
use App\Questions\Reading;
use App\Questions\ReadingFailed;
use Illuminate\Support\Facades\Queue;

/**
 * Says "yes" to everything with a quote from the listing and remembers the calls.
 */
function agreeingReader(?int $failsAfter = null): ListingReader
{
    return new class($failsAfter) implements ListingReader
    {
        /** @var list<array<int, string>> */
        public array $calls = [];

        public function __construct(private ?int $failsAfter) {}

        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            if (count($this->calls) === $this->failsAfter) {
                throw new ReadingFailed('The model is overloaded.');
            }
            $this->calls[] = $questions;

            return new Reading(array_map(fn (int $id) => new ModelAnswer($id, Answer::Yes, 'Можна'), array_keys($questions)), 'gpt-6-luna', 1000, 200);
        }
    };
}

/** A search the listing suits, with a wish for each of the criteria */
function decisionWithWishes(Listing $listing, Criterion ...$criteria): Decision
{
    $decision = Decision::factory()->for($listing)->create();
    foreach ($criteria as $criterion) {
        SearchCriterion::factory()->for($criterion)->create(['search_id' => $decision->search_id]);
    }

    return $decision;
}

beforeEach(function () {
    Queue::fake();
    $this->listing = Listing::factory()->create(['description' => 'Можна']);
    app()->instance(ListingReader::class, $this->reader = agreeingReader());
});

it('asks about the wishes before the card, and only when there are some', function () {
    $city = City::factory()->create();
    $listing = Listing::factory()->for($city)->create();
    $plain = Search::factory()->for($city)->create();
    $withWishes = SearchCriterion::factory()->for(Criterion::factory())->create(['search_id' => Search::factory()->for($city)])->search_id;

    app()->call([new MatchListing($listing), 'handle']);

    Queue::assertPushed(SendCard::class, fn (SendCard $job) => $job->decision->search_id === $plain->id);
    Queue::assertPushed(AnswerWishes::class, fn (AnswerWishes $job) => $job->decision->search_id === $withWishes);
    Queue::assertCount(2);
});

it('saves the answers and sends the card', function () {
    $cat = Criterion::factory()->create(['question' => 'Чи можна жити з котом?']);
    $decision = decisionWithWishes($this->listing, $cat);

    app()->call([new AnswerWishes($decision), 'handle']);

    expect($this->reader->calls)->toBe([[$cat->id => 'Чи можна жити з котом?']])
        ->and(ListingAnswer::sole()->only('listing_id', 'criterion_id', 'answer', 'quote'))
        ->toBe(['listing_id' => $this->listing->id, 'criterion_id' => $cat->id, 'answer' => Answer::Yes, 'quote' => 'Можна']);
    Queue::assertPushed(SendCard::class, fn (SendCard $job) => $job->decision->is($decision));
    expect($decision->fresh()->only('status', 'reason'))->toBe(['status' => DecisionStatus::Approved, 'reason' => null]);
});

it('asks once for everybody and does not pay for a ready answer', function () {
    [$cat, $lift, $parking, $other] = Criterion::factory(4)->create();
    ListingAnswer::factory()->create(['listing_id' => $this->listing->id, 'criterion_id' => $parking->id]);
    $first = decisionWithWishes($this->listing, $cat, $parking);
    $second = decisionWithWishes($this->listing, $cat, $lift);
    // Another flat suits this search, its question is not about ours
    decisionWithWishes(Listing::factory()->create(), $other);

    app()->call([new AnswerWishes($first), 'handle']);
    app()->call([new AnswerWishes($second), 'handle']);

    expect(array_map(array_keys(...), $this->reader->calls))->toBe([[$cat->id, $lift->id]]);
    Queue::assertPushed(SendCard::class, 2);
});

it('asks fifteen questions at once and keeps what is paid when the next call fails', function () {
    app()->instance(ListingReader::class, $reader = agreeingReader(failsAfter: 1));
    $decision = decisionWithWishes($this->listing, ...Criterion::factory(20)->create());

    expect(fn () => app()->call([new AnswerWishes($decision), 'handle']))->toThrow(ReadingFailed::class)
        ->and($reader->calls)->toHaveCount(1)
        ->and(ListingAnswer::count())->toBe(15);
    Queue::assertNothingPushed();

    app()->instance(ListingReader::class, $reader = agreeingReader());
    app()->call([new AnswerWishes($decision), 'handle']);

    expect($reader->calls[0])->toHaveCount(5);
    Queue::assertPushed(SendCard::class, 1);
});

it('sends the card without the answers when the model keeps failing', function () {
    $decision = decisionWithWishes($this->listing, Criterion::factory()->create());

    (new AnswerWishes($decision))->failed();

    Queue::assertPushed(SendCard::class, fn (SendCard $job) => $job->decision->is($decision));
});

it('rejects by the opposite answer to a required wish and keeps the reasons', function () {
    [$commission, $deposit] = Criterion::factory(2)->create();
    $decision = Decision::factory()->for($this->listing)->create();
    SearchCriterion::factory()->for($commission)->create(['search_id' => $decision->search_id, 'wish' => 'Без комісії', 'expected' => Answer::No, 'required' => true]);
    SearchCriterion::factory()->for($deposit)->create(['search_id' => $decision->search_id, 'wish' => 'Без застави', 'expected' => Answer::No, 'required' => true]);

    app()->call([new AnswerWishes($decision), 'handle']);

    expect($decision->fresh()->only('status', 'reason'))
        ->toBe(['status' => DecisionStatus::Rejected, 'reason' => "Без комісії: «Можна»\nБез застави: «Можна»"]);
    Queue::assertNothingPushed();
});

it('rejects one search and sends the card for another by the same answer', function () {
    $furniture = Criterion::factory()->create();
    [$with, $without] = Decision::factory(2)->for($this->listing)->create();
    SearchCriterion::factory()->for($furniture)->create(['search_id' => $with->search_id, 'expected' => Answer::Yes, 'required' => true]);
    SearchCriterion::factory()->for($furniture)->create(['search_id' => $without->search_id, 'expected' => Answer::No, 'required' => true]);

    app()->call([new AnswerWishes($with), 'handle']);
    app()->call([new AnswerWishes($without), 'handle']);

    expect($with->fresh()->status)->toBe(DecisionStatus::Approved)
        ->and($without->fresh()->status)->toBe(DecisionStatus::Rejected);
    Queue::assertPushed(SendCard::class, fn (SendCard $job) => $job->decision->is($with));
    Queue::assertCount(1);
});

it('rejects by the answers it has when the model keeps failing', function () {
    $decision = Decision::factory()->for($this->listing)->create();
    [$answered, $unanswered] = SearchCriterion::factory(2)->create(['search_id' => $decision->search_id, 'required' => true]);
    ListingAnswer::factory()->create(['listing_id' => $this->listing->id, 'criterion_id' => $answered->criterion_id, 'answer' => Answer::No, 'quote' => 'без тварин']);

    (new AnswerWishes($decision))->failed();

    expect($decision->fresh()->status)->toBe(DecisionStatus::Rejected);
    Queue::assertNothingPushed();
});
