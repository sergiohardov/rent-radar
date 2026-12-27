<?php

namespace App\Services\Feedback;

use App\Enums\FeedbackStatus;
use App\Models\Feedback;

/**
 * The confirmed mistakes of the model as labelled listings for models:compare. Saved next to the
 * others in tests/Fixtures/model-eval they show whether a new instruction or model still makes them.
 */
final class ModelMistakes
{
    /**
     * @return array{questions: array<string, string>, cases: list<array{id: string, listing: array<string, mixed>, expected: array<string, list<string>>}>}
     */
    public function all(): array
    {
        $questions = $cases = [];
        $feedback = Feedback::with('criterion')->where('status', FeedbackStatus::Confirmed)->whereNotNull('right_answer')->orderBy('id')->get();

        foreach ($feedback as $one) {
            // The question was joined with another or deleted
            if ($one->criterion === null || $one->right_answer === null) {
                continue;
            }

            $key = "q{$one->criterion_id}";
            $questions[$key] = $one->criterion->question;
            $cases[] = [
                'id' => "feedback-{$one->id}",
                // As the model has read it, see AskListing
                'listing' => array_intersect_key($one->snapshot['listing'], array_flip(['title', 'address', 'description', 'details'])),
                'expected' => [$key => [$one->right_answer->value]],
            ];
        }

        return ['questions' => $questions, 'cases' => $cases];
    }
}
