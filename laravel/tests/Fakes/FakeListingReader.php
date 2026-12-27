<?php

namespace Tests\Fakes;

use App\Ai\ModelUsage;
use App\Contracts\ListingReader;
use App\Services\Questions\ModelAnswer;
use App\Services\Questions\Reading;

/**
 * Gives the answers it was made with and remembers the text it was shown.
 */
final class FakeListingReader implements ListingReader
{
    public ?string $text = null;

    /** @var list<ModelAnswer> */
    private readonly array $answers;

    public function __construct(ModelAnswer ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function ask(string $text, array $questions, ?string $model = null): Reading
    {
        $this->text = $text;

        return new Reading($this->answers, new ModelUsage($model ?? 'claude-haiku-5-5', 1000, 200));
    }
}
