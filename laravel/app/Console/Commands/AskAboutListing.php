<?php

namespace App\Console\Commands;

use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Services\Questions\AskListing;
use Illuminate\Console\Command;

/**
 * Asks a real model and only prints: nothing is stored or sent. Costs a fraction of a cent.
 */
class AskAboutListing extends Command
{
    protected $signature = 'listings:ask
        {listing : the id of a saved listing}
        {questions* : questions in quotes, one or more}
        {--model= : a model from config/ai.php, the default one if omitted}';

    protected $description = 'Ask a language model questions about a saved listing';

    public function handle(AskListing $ask): int
    {
        $listing = Listing::find($this->argument('listing'));
        if ($listing === null) {
            $this->error("No listing with id {$this->argument('listing')}");

            return self::FAILURE;
        }

        $model = $this->option('model') ?? config('ai.model');
        if (! array_key_exists($model, config('ai.models'))) {
            $this->error("No model {$model} in config/ai.php, there are: ".implode(', ', array_keys(config('ai.models'))));

            return self::FAILURE;
        }

        /** @var non-empty-list<string> $questions */
        $questions = $this->argument('questions');
        $startedAt = microtime(true);

        try {
            $reading = $ask->ask($listing, $questions, $model);
        } catch (ModelFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($listing->url);
        $this->table(['Question', 'Answer', 'Quote'], array_map(
            fn ($answer) => [$questions[$answer->question], $answer->answer->value, $answer->quote ?? '-'],
            $reading->answers,
        ));
        $this->line(sprintf(
            '%s: %d tokens in, %d out, $%.5f, %.1f s',
            $reading->usage->model, $reading->usage->inputTokens, $reading->usage->outputTokens, $reading->usage->costUsd(), microtime(true) - $startedAt,
        ));

        return self::SUCCESS;
    }
}
