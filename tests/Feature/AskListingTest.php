<?php

use App\Models\Listing;
use App\Questions\Answer;
use App\Questions\AskListing;
use App\Questions\ModelAnswer;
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
