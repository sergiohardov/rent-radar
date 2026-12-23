<?php

use App\Questions\Answer;
use App\Questions\ListingAnswer;
use App\Questions\ListingReader;
use App\Questions\Reading;
use App\Questions\ReadingFailed;
use Tests\Fakes\FakeListingReader;

const CASES = 'tests/Fixtures/model-eval/cases.json';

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
        new ListingAnswer(0, Answer::No, 'Без тварин'),
        new ListingAnswer(1, Answer::Unknown, null),
        new ListingAnswer(2, Answer::Yes, 'Є ліфт'),
        new ListingAnswer(3, Answer::Unknown, null),
    ));

    $this->artisan('models:compare', ['--model' => ['gpt-6-luna'], '--cases' => labelledListing([
        'cat' => ['no'],
        'lift' => ['yes'],
        'owner' => ['no', 'unknown'],
        'parking' => ['unknown'],
    ])])
        ->expectsOutputToContain('olx-1 lift: unknown, expected yes')
        ->expectsOutputToContain('olx-1 owner: yes, expected no or unknown "Є ліфт"')
        ->expectsOutputToContain('gpt-6-luna | 2     | 1            | 1     | 0         | $0.00020')
        ->assertSuccessful();
});

it('counts the listings a model gave no answer about', function () {
    $this->app->instance(ListingReader::class, new class implements ListingReader
    {
        public function ask(string $text, array $questions, ?string $model = null): Reading
        {
            throw new ReadingFailed('The model is overloaded.');
        }
    });

    $this->artisan('models:compare', ['--model' => ['gpt-6-luna'], '--cases' => labelledListing(['cat' => ['no']])])
        ->expectsOutputToContain('olx-1: The model is overloaded.')
        ->expectsOutputToContain('gpt-6-luna | 0     | 0            | 0     | 1')
        ->assertSuccessful();
});

test('the labelled listings are filled in correctly', function () {
    $data = json_decode(file_get_contents(base_path(CASES)), true);

    expect($data['cases'])->toHaveCount(31);
    foreach ($data['cases'] as $case) {
        expect($case['listing']['description'])->toBeString()
            ->and(array_diff(array_keys($case['expected']), array_keys($data['questions'])))->toBe([])
            ->and(array_diff(array_merge(...array_values($case['expected'])), array_column(Answer::cases(), 'value')))->toBe([]);
    }
});
