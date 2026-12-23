<?php

namespace Tests\Fakes;

use App\Questions\ListingAnswer;
use App\Questions\ListingReader;
use App\Questions\Reading;

/**
 * Gives the answers it was made with and remembers the text it was shown.
 */
final class FakeListingReader implements ListingReader
{
    public ?string $text = null;

    /** @var list<ListingAnswer> */
    private readonly array $answers;

    public function __construct(ListingAnswer ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function ask(string $text, array $questions, ?string $model = null): Reading
    {
        $this->text = $text;

        return new Reading($this->answers, $model ?? 'claude-haiku-5-5', 1000, 200);
    }
}
