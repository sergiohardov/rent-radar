<?php

namespace App\Services\Questions;

use App\Ai\Agents\QuestionsAgent;
use App\Ai\LanguageModel;
use App\Ai\ModelUsage;
use App\Ai\UntrustedText;
use App\Contracts\ListingReader;
use App\Enums\Answer;
use App\Exceptions\ModelFailed;

final class AiListingReader implements ListingReader
{
    public function __construct(
        private readonly LanguageModel $model,
    ) {}

    public function ask(string $text, array $questions, ?string $model = null): Reading
    {
        $reply = $this->model->ask(new QuestionsAgent, $this->prompt($text, $questions), $model);

        return new Reading($this->answers($reply->data['answers'] ?? [], $questions, $reply->usage), $reply->usage);
    }

    /**
     * @param  array<int, string>  $questions
     */
    private function prompt(string $text, array $questions): string
    {
        $lines = array_map(fn (int $id, string $question) => "{$id}. {$question}", array_keys($questions), $questions);

        return UntrustedText::wrap('listing', $text)."\n\nQuestions:\n".implode("\n", $lines);
    }

    /**
     * The schema guarantees the shape, but not that every question is answered once.
     *
     * @param  array<array{id: int, answer: string, quote: string|null}>  $answers
     * @param  array<int, string>  $questions
     * @return list<ModelAnswer>
     */
    private function answers(array $answers, array $questions, ModelUsage $usage): array
    {
        $answered = array_column($answers, 'id');
        $asked = array_keys($questions);
        sort($answered);
        sort($asked);
        if ($answered !== $asked) {
            throw new ModelFailed("{$usage->model} was asked ".implode(', ', $asked).' and answered '.(implode(', ', $answered) ?: 'nothing').'.', $usage);
        }

        return array_map(
            fn (array $answer) => new ModelAnswer($answer['id'], Answer::from($answer['answer']), $answer['quote']),
            array_values($answers),
        );
    }
}
