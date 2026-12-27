<?php

use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Exceptions\ModelFailed;
use App\Services\Questions\ModelAnswer;
use App\Services\Questions\Reading;
use Tests\Fakes\FakeListingReader;

/** @param  array<string, list<string>>  $expected */
function labelledListing(array $expected): string
{
    $path = 'storage/framework/testing/cases-'.bin2hex(random_bytes(6)).'.json';
    file_put_contents(base_path($path), json_encode([
        'questions' => ['cat' => 'Чи можна з котом?', 'lift' => 'Чи є ліфт?', 'owner' => 'Чи здає власник?', 'parking' => 'Чи є паркінг?'],
        'cases' => [['id' => 'olx-1', 'listing' => ['title' => null, 'description' => 'Без тварин. Є ліфт.'], 'expected' => $expected]],
    ]));
    test()->beforeApplicationDestroyed(fn () => unlink(base_path($path)));

    return $path;
}

it('tells a wrong answer from a vague one', function () {
    $this->app->instance(ListingReader::class, new FakeListingReader(
        new ModelAnswer(0, Answer::No, 'Без тварин'),
        new ModelAnswer(1, Answer::Unknown, null),
        new ModelAnswer(2, Answer::Yes, 'Є ліфт'),
        new ModelAnswer(3, Answer::Unknown, null),
    ));

    $this->artisan('models:compare', ['--model' => ['gpt-6-luna'], '--cases' => [labelledListing([
        'cat' => ['no'],
        'lift' => ['yes'],
        'owner' => ['no', 'unknown'],
        'parking' => ['unknown'],
    ])]])
        ->expectsOutputToContain('olx-1 lift: unknown, expected yes')
        ->expectsOutputToContain('olx-1 owner: yes, expected no or unknown "Є ліфт"')
        ->expectsOutputToContain('gpt-6-luna | 2     | 1            | 1     | 0         | $0.00020')
        ->assertSuccessful();
});

it('reads one part of the listings', function () {
    $this->app->instance(ListingReader::class, new FakeListingReader(new ModelAnswer(0, Answer::No, 'Без тварин')));

    // there is one listing, and it is in the first half
    $this->artisan('models:compare', ['--model' => ['gpt-6-luna'], '--part' => '2/2', '--cases' => [labelledListing(['cat' => ['no']])]])
        ->expectsOutputToContain('gpt-6-luna | 0     | 0            | 0     | 0');
});

it('counts the listings a model gave no answer about', function () {
    $this->app->instance(ListingReader::class, new class implements ListingReader
    {
        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            throw new ModelFailed('The model is overloaded.');
        }
    });

    $this->artisan('models:compare', ['--model' => ['gpt-6-luna'], '--cases' => [labelledListing(['cat' => ['no']])]])
        ->expectsOutputToContain('olx-1: The model is overloaded.')
        ->expectsOutputToContain('gpt-6-luna | 0     | 0            | 0     | 1')
        ->assertSuccessful();
});

test('the labelled listings are filled in correctly', function (string $file, int $count) {
    $data = json_decode(file_get_contents(base_path("tests/Fixtures/model-eval/{$file}.json")), true);

    expect($data['cases'])->toHaveCount($count);
    foreach ($data['cases'] as $case) {
        expect($case['listing']['description'])->toBeString()
            ->and(array_diff(array_keys($case['expected']), array_keys($data['questions'])))->toBe([])
            ->and(array_diff(array_merge(...array_values($case['expected'])), array_column(Answer::cases(), 'value')))->toBe([]);
    }
})->with([['cases', 31], ['cases-with-marks', 9]]);
