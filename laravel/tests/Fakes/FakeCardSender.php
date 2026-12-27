<?php

namespace Tests\Fakes;

use App\Contracts\CardSender;
use App\Models\Decision;
use Throwable;

/**
 * Remembers the cards instead of sending them. The given failures come first, one per card.
 */
final class FakeCardSender implements CardSender
{
    /** @var list<int> ids of the decisions */
    public array $sent = [];

    /** @var list<Throwable> */
    private array $failures;

    public function __construct(Throwable ...$failures)
    {
        $this->failures = array_values($failures);
    }

    public function send(Decision $decision): int
    {
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        $this->sent[] = $decision->id;

        return 1000 + count($this->sent);
    }
}
