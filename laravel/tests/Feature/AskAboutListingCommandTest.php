<?php

use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Services\Questions\ModelAnswer;
use App\Services\Questions\Reading;
use Tests\Fakes\FakeListingReader;

it('prints the answers, the quotes and the price', function () {
    $listing = Listing::factory()->create(['description' => 'Можна з котом']);
    $this->app->instance(ListingReader::class, new FakeListingReader(
        new ModelAnswer(0, Answer::Yes, 'Можна з котом'),
        new ModelAnswer(1, Answer::No, 'ліфта немає'),
    ));

    $this->artisan('listings:ask', ['listing' => $listing->id, 'questions' => ['Чи можна з котом?', 'Чи є ліфт?'], '--model' => 'gpt-6-luna'])
        ->expectsTable(['Question', 'Answer', 'Quote'], [
            ['Чи можна з котом?', 'yes', 'Можна з котом'],
            // The quote is not in the listing
            ['Чи є ліфт?', 'unknown', '-'],
        ])
        ->expectsOutputToContain('gpt-6-luna: 1000 tokens in, 200 out, $0.00020')
        ->assertSuccessful();
});

it('explains what went wrong', function (Closure $arguments, string $message) {
    $this->app->instance(ListingReader::class, new class implements ListingReader
    {
        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            throw new ModelFailed('The model is overloaded.');
        }
    });

    $this->artisan('listings:ask', $arguments() + ['questions' => ['Чи є ліфт?']])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'no such listing' => [fn () => ['listing' => 999], 'No listing with id 999'],
    'no such model' => [fn () => ['listing' => Listing::factory()->create()->id, '--model' => 'some-model'], 'No model some-model'],
    'the model failed' => [fn () => ['listing' => Listing::factory()->create()->id], 'The model is overloaded.'],
]);
