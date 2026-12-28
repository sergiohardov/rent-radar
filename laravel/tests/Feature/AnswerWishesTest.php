<?php

use App\Ai\ModelAnswer;
use App\Ai\ModelUsage;
use App\Ai\Reading;
use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Enums\DailyLimit;
use App\Enums\DecisionStatus;
use App\Enums\SearchStatus;
use App\Exceptions\ModelFailed;
use App\Jobs\AnswerWishes;
use App\Jobs\MatchListing;
use App\Jobs\SendCard;
use App\Mail\DailyLimitMail;
use App\Models\Admin;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\ModelCall;
use App\Models\Search;
use App\Models\SearchCriterion;
use App\Models\Settings;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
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

        public ?Closure $meanwhile = null;

        public function __construct(private ?int $failsAfter) {}

        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            if (count($this->calls) === $this->failsAfter) {
                throw new ModelFailed('The model is overloaded.');
            }
            $this->calls[] = $questions;
            ($this->meanwhile ?? fn () => null)();

            return new Reading(array_map(fn (int $id) => new ModelAnswer($id, Answer::Yes, 'Можна'), array_keys($questions)), new ModelUsage('gpt-6-luna', 1000, 200));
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

it('does not ask for a search that is paused', function () {
    [$ours, $theirs] = Criterion::factory(2)->create();
    $active = decisionWithWishes($this->listing, $ours);
    decisionWithWishes($this->listing, $theirs)->search->update(['status' => SearchStatus::Paused]);

    app()->call([new AnswerWishes($active), 'handle']);

    expect(array_map(array_keys(...), $this->reader->calls))->toBe([[$ours->id]]);
});

it('asks fifteen questions at once and keeps what is paid when the next call fails', function () {
    app()->instance(ListingReader::class, $reader = agreeingReader(failsAfter: 1));
    $decision = decisionWithWishes($this->listing, ...Criterion::factory(20)->create());

    expect(fn () => app()->call([new AnswerWishes($decision), 'handle']))->toThrow(ModelFailed::class)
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

it('sends the card at once without asking when the day has cost too much', function () {
    Mail::fake();
    Settings::current()->fill(['technical_email' => 'tech@example.com'])->save();
    ModelCall::factory()->create(['cost' => 500_000]);
    [$first, $second] = [decisionWithWishes($this->listing, Criterion::factory()->create()), decisionWithWishes($this->listing, Criterion::factory()->create())];

    app()->call([new AnswerWishes($first), 'handle']);
    app()->call([new AnswerWishes($second), 'handle']);

    expect($this->reader->calls)->toBe([])->and(ListingAnswer::count())->toBe(0);
    Queue::assertPushed(SendCard::class, 2);
    // One letter a day
    Mail::assertQueuedCount(1);
    Mail::assertQueued(DailyLimitMail::class, 'tech@example.com');
});

it('writes to nobody about the limit when there is no address', function () {
    Mail::fake();
    Admin::factory()->create();
    ModelCall::factory()->create(['cost' => 500_000]);

    app()->call([new AnswerWishes(decisionWithWishes($this->listing, Criterion::factory()->create())), 'handle']);

    Queue::assertPushed(SendCard::class, 1);
    Mail::assertNothingQueued();
});

it('asks again after midnight in Kyiv, and writes again when it is too much again', function () {
    Mail::fake();
    Settings::current()->fill(['technical_email' => 'tech@example.com'])->save();
    $this->travelTo('2026-12-23 21:50:00');
    ModelCall::factory()->create(['cost' => 500_000]);
    app()->call([new AnswerWishes(decisionWithWishes($this->listing, Criterion::factory()->create())), 'handle']);

    $this->travelTo('2026-12-23 22:10:00');
    app()->call([new AnswerWishes(decisionWithWishes($this->listing, Criterion::factory()->create())), 'handle']);
    expect($this->reader->calls)->toHaveCount(1);
    Mail::assertQueuedCount(1);

    ModelCall::factory()->create(['cost' => 500_000]);
    app()->call([new AnswerWishes(decisionWithWishes($this->listing, Criterion::factory()->create())), 'handle']);
    expect($this->reader->calls)->toHaveCount(1);
    Mail::assertQueuedCount(2);
});

it('uses the limit set by an admin and still rejects by the answers it has', function () {
    Mail::fake();
    Settings::current()->fill(['daily_limit_cents' => 0, 'technical_email' => 'tech@example.com'])->save();
    $decision = Decision::factory()->for($this->listing)->create();
    [$answered] = SearchCriterion::factory(2)->create(['search_id' => $decision->search_id, 'required' => true]);
    ListingAnswer::factory()->create(['listing_id' => $this->listing->id, 'criterion_id' => $answered->criterion_id, 'answer' => Answer::No, 'quote' => 'без тварин']);

    app()->call([new AnswerWishes($decision), 'handle']);

    expect($this->reader->calls)->toBe([])->and($decision->fresh()->status)->toBe(DecisionStatus::Rejected);
    // Zero is not an accident
    Mail::assertNothingQueued();
});

it('answers about listings when people have used up the limit for descriptions', function () {
    ModelCall::factory()->create(['user_id' => User::factory(), 'cost' => 900_000]);

    app()->call([new AnswerWishes(decisionWithWishes($this->listing, Criterion::factory()->create())), 'handle']);

    expect($this->reader->calls)->toHaveCount(1)
        // these are not calls of the person whose search it is
        ->and(ModelCall::latest('id')->first()->user_id)->toBeNull();
});

it('explains the limit in the letter', function (DailyLimit $limit, string $consequence) {
    $mail = new DailyLimitMail($limit, 0.5);

    $mail->assertHasSubject(config('app.name').': межу витрат на модель вичерпано');
    $mail->assertSeeInText('$0.50');
    $mail->assertSeeInText($consequence);
    $mail->assertSeeInText('/admin/settings');
})->with([
    [DailyLimit::Listings, 'без відповідей на побажання'],
    [DailyLimit::Descriptions, 'створити чи змінити пошук не можна'],
]);

it('divides the cost of a call among those whose questions were in it', function () {
    Queue::fake([SendCard::class]);
    $listing = Listing::factory()->create();
    [$cat, $lift] = Criterion::factory(2)->create();
    $first = decisionWithWishes($listing, $cat);
    $second = decisionWithWishes($listing, $cat, $lift);
    // this one has no questions
    $third = Decision::factory()->for($listing)->create();
    app()->instance(ListingReader::class, agreeingReader());

    AnswerWishes::dispatchSync($first);

    $call = ModelCall::sole();
    expect($call->users->pluck('pivot.cost', 'id')->sum())->toBe($call->cost)
        ->and($call->users->pluck('id')->sort()->values()->all())->toBe([$first->search->user_id, $second->search->user_id]);
});

it('does not keep answers about a text that has changed while the model was reading it', function () {
    $decision = decisionWithWishes($this->listing, Criterion::factory()->create());
    // The bot reads the card again at the same time
    $this->reader->meanwhile = fn () => Listing::whereKey($this->listing->id)->update(['description' => 'Можна, але без тварин']);

    app()->call([new AnswerWishes($decision), 'handle']);

    expect(ListingAnswer::count())->toBe(0)
        // it is paid for all the same
        ->and(ModelCall::count())->toBe(1);
    // A changed listing is matched anew, and that asks about the new text
    Queue::assertNothingPushed();
});
