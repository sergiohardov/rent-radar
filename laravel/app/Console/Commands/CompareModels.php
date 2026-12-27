<?php

namespace App\Console\Commands;

use App\Enums\Answer;
use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Services\Questions\AskListing;
use App\Services\Questions\ModelScore;
use Illuminate\Console\Command;

/**
 * Asks real models about real listings with known answers. For development: the
 * listings are not in the production build. Spends money, less than a dollar for
 * all the models.
 */
class CompareModels extends Command
{
    protected $signature = 'models:compare
        {--model=* : models from config/ai.php, all of them if omitted}
        {--cases=* : files with labelled listings, all of them if omitted}
        {--part=1/1 : 2/4 is the second quarter of the listings, to run the quarters at the same time}';

    protected $description = 'Compare language models on listings with known answers (calls the real APIs)';

    /** The second one has what a site keeps apart from the text */
    private const CASES = ['tests/Fixtures/model-eval/cases.json', 'tests/Fixtures/model-eval/cases-with-marks.json'];

    public function handle(AskListing $ask): int
    {
        [$part, $parts] = array_map(intval(...), explode('/', (string) $this->option('part')));
        $sets = array_map(
            fn (?string $file) => json_decode((string) file_get_contents(base_path((string) $file)), true),
            array_filter($this->option('cases')) ?: self::CASES,
        );
        /** @var list<string> $models */
        $models = $this->option('model') ?: array_keys(config('ai.models'));
        $rows = [];

        foreach ($models as $model) {
            $this->info($model);
            $score = new ModelScore;

            foreach ($sets as $set) {
                foreach ($set['cases'] as $number => $case) {
                    if ($number % $parts === $part - 1) {
                        $this->check($ask, $model, $case, $set['questions'], $score);
                    }
                }
            }

            $rows[] = [
                $model,
                $score->right,
                $score->wrong,
                $score->vague,
                $score->failed,
                sprintf('$%.5f', $score->costPerListing()),
                sprintf('%.1f s', $score->secondsPerListing()),
            ];
        }

        $this->newLine();
        $this->table(['Model', 'Right', 'Wrong yes/no', 'Vague', 'No answer', 'Cost per listing', 'Time per listing'], $rows);

        return self::SUCCESS;
    }

    /**
     * @param  array{id: string, listing: array<string, mixed>, expected: array<string, list<string>>}  $case
     * @param  array<string, string>  $allQuestions
     */
    private function check(AskListing $ask, string $model, array $case, array $allQuestions, ModelScore $score): void
    {
        // The model gets numbers, as in the app, the keys are only for people
        $keys = array_keys($case['expected']);
        $questions = array_map(fn (string $key) => $allQuestions[$key], $keys);
        $startedAt = microtime(true);

        try {
            /** @var non-empty-list<string> $questions */
            $reading = $ask->ask(new Listing($case['listing']), $questions, $model);
        } catch (ModelFailed $e) {
            $score->failed++;
            $this->error("  {$case['id']}: {$e->getMessage()}");

            return;
        }

        $score->addReading($reading, microtime(true) - $startedAt);

        foreach ($reading->answers as $answer) {
            $key = $keys[$answer->question];
            $expected = array_map(Answer::from(...), $case['expected'][$key]);

            if (! $score->add($expected, $answer->answer)) {
                $this->line(sprintf(
                    '  %s %s: %s, expected %s%s',
                    $case['id'], $key, $answer->answer->value, implode(' or ', $case['expected'][$key]),
                    $answer->quote !== null ? " \"{$answer->quote}\"" : '',
                ));
            }
        }
    }
}
