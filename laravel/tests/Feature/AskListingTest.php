<?php

use App\Ai\ModelUsage;
use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Models\ModelCall;
use App\Services\Questions\AskListing;
use App\Services\Questions\ModelAnswer;
use App\Services\Questions\Reading;
use Tests\Fakes\FakeListingReader;

function checkedAnswer(string $description, Answer $answer, ?string $quote): ModelAnswer
{
    $listing = Listing::factory()->make(['title' => 'Здам квартиру', 'address' => 'Аркадія', 'description' => $description]);
    $reader = new FakeListingReader(new ModelAnswer(0, $answer, $quote));

    return (new AskListing($reader))->ask($listing, ['Чи можна з котом?'])->answers[0];
}

it('shows the model the title, the address and the description', function () {
    $listing = Listing::factory()->make(['title' => 'Здам квартиру', 'address' => null, 'description' => 'Можна з котом']);
    $reader = new FakeListingReader(new ModelAnswer(0, Answer::Unknown, null));

    (new AskListing($reader))->ask($listing, ['Чи можна з котом?']);

    expect($reader->text)->toBe("Здам квартиру\n\nМожна з котом");
});

it('shows the marks of the site and takes a quote from them', function () {
    $listing = Listing::factory()->make(['address' => null, 'description' => 'Здам квартиру', 'details' => ['Без тварин', 'Тихий двір']]);
    $reader = new FakeListingReader(new ModelAnswer(0, Answer::No, 'Без тварин'));

    $answer = (new AskListing($reader))->ask($listing, ['Чи можна з котом?'])->answers[0];

    expect($reader->text)->toBe("Здам квартиру\n\nПозначки на сайті: Без тварин; Тихий двір")
        ->and($answer->answer)->toBe(Answer::No);
});

it('takes an answer whose quote is in the listing', function (string $description, string $quote) {
    $answer = checkedAnswer($description, Answer::Conditional, $quote);

    expect($answer->answer)->toBe(Answer::Conditional)
        ->and($answer->quote)->toBe($quote);
})->with([
    'word for word' => ['Здам. С животными по договорённости.', 'С животными по договорённости'],
    'another case and marks' => ['Здам! С ЖИВОТНЫМИ - по договорённости!!!', 'с животными, по договорённости'],
    'a new line and emoji inside' => ["Тварини 🐈\nза домовленістю", 'Тварини за домовленістю'],
    'an apostrophe of another kind' => ["Сім'я без тварин", 'сім’я без тварин'],
]);

it('does not take an answer without a true quote', function (?string $quote) {
    $answer = checkedAnswer('Здам квартиру. Без котів і собак.', Answer::No, $quote);

    expect($answer->answer)->toBe(Answer::Unknown)
        ->and($answer->quote)->toBeNull();
})->with([
    'no quote' => [null],
    'an empty quote' => [' ... '],
    'invented' => ['тварини заборонені'],
    'translated' => ['без котов и собак'],
    'glued of two pieces' => ['Здам і собак'],
    'a part of a word' => ['без кот'],
]);

it('drops the quote of an unknown answer', function () {
    expect(checkedAnswer('Здам квартиру', Answer::Unknown, 'Здам квартиру')->quote)->toBeNull();
});

it('writes down what a call has cost', function () {
    $listing = Listing::factory()->create();

    (new AskListing(new FakeListingReader(new ModelAnswer(0, Answer::Unknown, null))))->ask($listing, ['Чи можна з котом?'], 'gpt-6-luna');

    // 1000 tokens in for $0.10 and 200 out for $0.50 a million
    expect(ModelCall::sole()->only('listing_id', 'model', 'input_tokens', 'output_tokens', 'cost', 'failed'))
        ->toBe(['listing_id' => $listing->id, 'model' => 'gpt-6-luna', 'input_tokens' => 1000, 'output_tokens' => 200, 'cost' => 200, 'failed' => false]);
});

it('writes down a failed call and what was paid for it', function (?ModelUsage $paid, int $cost) {
    $reader = new class($paid) implements ListingReader
    {
        public function __construct(private ?ModelUsage $paid) {}

        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            throw new ModelFailed('No answers.', $this->paid);
        }
    };

    expect(fn () => (new AskListing($reader))->ask(Listing::factory()->make(), ['Чи можна з котом?']))->toThrow(ModelFailed::class)
        ->and(ModelCall::sole()->only('listing_id', 'cost', 'failed'))->toBe(['listing_id' => null, 'cost' => $cost, 'failed' => true]);
})->with([
    'a reply of no use' => [new ModelUsage('gpt-6-luna', 1000, 200), 200],
    'no reply at all' => [null, 0],
]);
