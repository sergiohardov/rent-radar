<?php

namespace App\Questions;

use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\AiException;

/**
 * Asks Claude or OpenAI through laravel/ai: the model decides which of them.
 */
final class AiListingReader implements ListingReader
{
    public function __construct(
        private readonly OpenAiKey $openAiKey,
    ) {}

    public function ask(string $text, array $questions, ?string $model = null): Reading
    {
        $model ??= config('ai.model');
        // Not config("ai.models.{$model}"): a name may have a dot in it
        $provider = config('ai.models')[$model]['provider']
            ?? throw new InvalidArgumentException("The model {$model} is not in config/ai.php.");

        // The package reads the key from the config when it first needs the provider
        config(['ai.providers.openai.key' => $this->openAiKey->current()]);

        try {
            $response = (new QuestionsAgent)->prompt($this->prompt($text, $questions), provider: $provider, model: $model);
        } catch (AiException|RequestException $e) {
            throw new ReadingFailed("{$model}: {$e->getMessage()}", previous: $e);
        }

        $paid = new Reading([], $model, $response->usage->inputTokens, $response->usage->outputTokens);

        // A refusal and an answer cut in the middle do not throw, they come back empty
        $answers = $response['answers'] ?? null;
        if (! is_array($answers)) {
            throw new ReadingFailed("{$model} gave no answers.", $paid);
        }

        return $paid->withAnswers($this->answers($answers, $questions, $paid));
    }

    /**
     * @param  array<int, string>  $questions
     */
    private function prompt(string $text, array $questions): string
    {
        $lines = array_map(fn (int $id, string $question) => "{$id}. {$question}", array_keys($questions), $questions);

        return "<listing>\n{$text}\n</listing>\n\nQuestions:\n".implode("\n", $lines);
    }

    /**
     * The schema guarantees the shape, but not that every question is answered once.
     *
     * @param  array<array{id: int, answer: string, quote: string|null}>  $answers
     * @param  array<int, string>  $questions
     * @return list<ModelAnswer>
     */
    private function answers(array $answers, array $questions, Reading $paid): array
    {
        $answered = array_column($answers, 'id');
        $asked = array_keys($questions);
        sort($answered);
        sort($asked);
        if ($answered !== $asked) {
            throw new ReadingFailed("{$paid->model} was asked ".implode(', ', $asked).' and answered '.(implode(', ', $answered) ?: 'nothing').'.', $paid);
        }

        return array_map(
            fn (array $answer) => new ModelAnswer($answer['id'], Answer::from($answer['answer']), $answer['quote']),
            array_values($answers),
        );
    }
}
